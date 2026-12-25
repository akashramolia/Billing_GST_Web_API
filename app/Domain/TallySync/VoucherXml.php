<?php

declare(strict_types=1);

namespace App\Domain\TallySync;

use App\Domain\Export\TallyMasters;
use App\Domain\Export\TallySalesXml;
use App\Enums\BillRefType;
use App\Enums\DrCr;
use App\Enums\SystemLedger;
use App\Enums\VoucherType;
use App\Models\BillReference;
use App\Models\Company;
use App\Models\Ledger;
use App\Models\Product;
use App\Models\TallyConnection;
use App\Models\TallyLink;
use App\Models\Voucher;
use App\Models\VoucherItem;
use App\Support\Money;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use XMLWriter;

/**
 * One of our vouchers as Tally import XML: first the masters Tally does not have yet, then the voucher, built from its
 * posted ledger entries so it balances exactly as here. The connector adds the envelope and the company name.
 */
final class VoucherXml
{
    /** @var array<string, true> masters already written for this voucher */
    private array $written = [];

    private XMLWriter $new;

    public function __construct(
        private readonly TallyConnection $connection,
        private readonly Company $company,
        private readonly TallyNames $names,
        private readonly TallyMasters $masters,
    ) {
        $this->masters->load();
    }

    /** Our name for a voucher in Tally: sending it again changes the same entry. */
    public static function remoteId(Voucher $v): string
    {
        return 'aristo-'.$v->company_id.'-'.str_replace('_', '-', $v->voucher_type->value).'-'.$v->id;
    }

    /** The voucher id in one of our remote ids, null when it is not ours. */
    public static function voucherId(?string $remoteId, int $companyId): ?int
    {
        return preg_match('/^aristo-(\d+)-[a-z-]+-(\d+)$/', (string) $remoteId, $m) && (int) $m[1] === $companyId ? (int) $m[2] : null;
    }

    /** The voucher type our entries are saved under in Tally ("Aristo Sales", unless the user picked another). */
    public static function typeName(TallyConnection $connection, VoucherType $type): string
    {
        return (string) $connection->setting('types.'.$type->value, 'Aristo '.$type->label());
    }

    /** @return list<array{kind: string, xml: string}> what to import, in order */
    public function parts(Voucher $v): array
    {
        $v->loadMissing(['items.product.unit', 'items.unit', 'entries', 'placeOfSupply', 'party.state']);
        $this->written = [];
        $this->new = self::writer();
        $typeName = self::typeName($this->connection, $v->voucher_type);
        if ($this->names->find(TallyLink::VOUCHER_TYPE, $typeName) === null) {
            $this->voucherType($typeName, (string) $v->voucher_type->tallyParent());
        }

        $w = self::writer();
        TallyMasters::message($w, fn () => $this->voucher($w, $v, $typeName));
        $masters = str_replace(TallyMasters::TALLY_CHR4, '&#4;', $this->new->outputMemory());
        $parts = $masters !== '' ? [['kind' => 'masters', 'xml' => $masters]] : [];

        return [...$parts, ['kind' => 'voucher', 'xml' => $w->outputMemory()]];
    }

    /** @return list<array{kind: string, xml: string}> */
    public static function cancel(string $date, int $tallyId, string $typeName): array
    {
        $w = self::writer();
        TallyMasters::message($w, function () use ($w, $date, $tallyId, $typeName): void {
            $w->startElement('VOUCHER');
            $w->writeAttribute('DATE', date('d-M-Y', (int) strtotime($date)));
            $w->writeAttribute('TAGNAME', 'MASTER ID');
            $w->writeAttribute('TAGVALUE', (string) $tallyId);
            $w->writeAttribute('ACTION', 'Cancel');
            $w->writeAttribute('VCHTYPE', $typeName);
            $w->writeElement('NARRATION', 'Cancelled in Aristo');
            $w->endElement();
        });

        return [['kind' => 'voucher', 'xml' => $w->outputMemory()]];
    }

    private function voucher(XMLWriter $w, Voucher $v, string $typeName): void
    {
        $type = $v->voucher_type;
        $sign = in_array($type, [VoucherType::Sales, VoucherType::DebitNote], true) ? 1 : -1;
        $stock = $type->hasItems() ? $v->items->filter(fn (VoucherItem $i) => $i->product !== null && ! $this->standsForLedger($i->product))->values() : collect();
        $invoice = $stock->isNotEmpty();
        $id = self::remoteId($v);
        $date = $v->date->format('Ymd');

        $w->startElement('VOUCHER');
        $w->writeAttribute('REMOTEID', $id);
        $w->writeAttribute('VCHTYPE', $typeName);
        $w->writeAttribute('ACTION', 'Create');
        $w->writeAttribute('OBJVIEW', $invoice ? 'Invoice Voucher View' : 'Accounting Voucher View');
        $party = $v->party ?? ($type->hasItems() ? Ledger::system(SystemLedger::Cash) : null);
        $partyName = $party !== null ? $this->ledgerName($party) : null;
        if ($party !== null) {
            $party->loadMissing('state');
            $address = TallyMasters::addressLines($v->billing_address);
            if ($address !== []) {
                TallyMasters::list($w, 'ADDRESS', $address);
            }
        }
        $w->writeElement('DATE', $date);
        $w->writeElement('EFFECTIVEDATE', $date);
        $w->writeElement('GUID', $id);
        TallyMasters::optional($w, 'NARRATION', $v->narration);
        $w->writeElement('VOUCHERTYPENAME', $typeName);
        $w->writeElement('VOUCHERNUMBER', TallyMasters::clean($v->voucher_number));
        TallyMasters::optional($w, 'REFERENCE', $v->reference_no);
        TallyMasters::optional($w, 'REFERENCEDATE', $v->reference_date?->format('Ymd'));
        if ($party !== null) {
            $buyer = TallyMasters::clean((string) ($v->billing_name ?: $party->name));
            $gstin = TallyMasters::clean((string) $v->billing_gstin);
            $pos = TallyMasters::stateName($v->placeOfSupply?->name);
            $w->writeElement('PARTYLEDGERNAME', (string) $partyName);
            $w->writeElement('PARTYNAME', $buyer);
            $w->writeElement('PARTYMAILINGNAME', $buyer);
            $w->writeElement('BASICBUYERNAME', $buyer);
            $w->writeElement('BASICBASEPARTYNAME', (string) $partyName);
            $w->writeElement('GSTREGISTRATIONTYPE', TallyMasters::registrationType($gstin));
            TallyMasters::optional($w, 'PARTYGSTIN', $gstin);
            TallyMasters::optional($w, 'STATENAME', TallyMasters::stateName($party->state?->name) ?? $pos);
            $w->writeElement('COUNTRYOFRESIDENCE', 'India');
            TallyMasters::optional($w, 'PLACEOFSUPPLY', $pos);
        }
        $w->writeElement('PERSISTEDVIEW', $invoice ? 'Invoice Voucher View' : 'Accounting Voucher View');
        if ($invoice) {
            $w->writeElement('VCHENTRYMODE', 'Item Invoice');
        }
        $w->writeElement('ISINVOICE', TallyMasters::yes($invoice));

        // What each ledger gets, credit positive. Stock lines carry their share inside themselves.
        /** @var list<array{0: int, 1: BigDecimal}> $entries */
        $entries = [];
        if ($type->hasItems()) {
            $net = [];
            foreach ($v->entries->sortBy('line_no') as $e) {
                $net[$e->ledger_id] = ($net[$e->ledger_id] ?? BigDecimal::zero())->plus(Money::of($e->credit))->minus(Money::of($e->debit));
            }
            $default = $v->main_ledger_id ?? Ledger::system(match ($type) {
                VoucherType::Sales => SystemLedger::Sales, VoucherType::Purchase => SystemLedger::Purchase,
                VoucherType::CreditNote => SystemLedger::SalesReturn, default => SystemLedger::PurchaseReturn,
            })->id;
            foreach ($stock as $item) {
                $ledgerId = $item->ledger_id ?? $default;
                $amount = Money::of($item->taxable_amount)->multipliedBy($sign);
                $net[$ledgerId] = ($net[$ledgerId] ?? BigDecimal::zero())->minus($amount);
                $this->stockLine($w, $item, $amount, $this->ledgerName(Ledger::withTrashed()->findOrFail($ledgerId)));
            }
            foreach (array_unique([$party->id, ...array_keys($net)]) as $ledgerId) {
                $entries[] = [$ledgerId, $net[$ledgerId] ?? BigDecimal::zero()];
            }
        } else {
            foreach ($v->entries->sortBy('line_no') as $e) {
                $entries[] = [$e->ledger_id, Money::of($e->credit)->minus(Money::of($e->debit))];
            }
        }

        $bills = BillReference::query()->where('voucher_id', $v->id)->orderBy('id')->get()->groupBy('ledger_id');
        foreach ($entries as [$ledgerId, $amount]) {
            if ($amount->isZero()) {
                continue;
            }
            $w->startElement($invoice ? 'LEDGERENTRIES.LIST' : 'ALLLEDGERENTRIES.LIST');
            $w->writeElement('LEDGERNAME', $this->ledgerName(Ledger::withTrashed()->findOrFail($ledgerId)));
            $w->writeElement('ISDEEMEDPOSITIVE', TallyMasters::yes($amount->isNegative()));
            $w->writeElement('ISPARTYLEDGER', TallyMasters::yes($party !== null && $ledgerId === $party->id));
            $w->writeElement('AMOUNT', Money::str($amount));
            foreach ($bills->pull($ledgerId, collect()) as $bill) {
                $this->bill($w, $bill, $v);
            }
            $w->endElement();
        }
        $w->endElement();
    }

    private function bill(XMLWriter $w, BillReference $bill, Voucher $v): void
    {
        $w->startElement('BILLALLOCATIONS.LIST');
        if ($bill->ref_type !== BillRefType::OnAccount) {
            $w->writeElement('NAME', TallyMasters::clean((string) $bill->bill_no));
        }
        $w->writeElement('BILLTYPE', match ($bill->ref_type) {
            BillRefType::New => 'New Ref', BillRefType::Against => 'Agst Ref', BillRefType::Advance => 'Advance', default => 'On Account',
        });
        if ($bill->ref_type === BillRefType::New && (int) $v->credit_days > 0) {
            $w->writeElement('BILLCREDITPERIOD', (int) $v->credit_days.' Days');
        }
        $w->writeElement('AMOUNT', Money::str($bill->dr_cr === DrCr::Dr ? Money::of($bill->amount)->negated() : $bill->amount));
        $w->endElement();
    }

    private function stockLine(XMLWriter $w, VoucherItem $item, BigDecimal $amount, string $ledgerName): void
    {
        /** @var Product $product */
        $product = $item->product;
        [$name, $unit] = $this->itemName($item);
        $qty = Money::of($item->qty);
        $rate = $qty->isZero() ? BigDecimal::zero() : Money::of($item->rate)->toScale(4);
        $quantity = ' '.$qty->strippedOfTrailingZeros().' '.$unit;
        $debit = TallyMasters::yes($amount->isNegative());

        $w->startElement('ALLINVENTORYENTRIES.LIST');
        $w->writeElement('STOCKITEMNAME', $name);
        if ($item->description !== null && $item->description !== $product->name) {
            TallyMasters::list($w, 'BASICUSERDESCRIPTION', TallyMasters::addressLines($item->description));
        }
        TallyMasters::optional($w, 'GSTHSNNAME', $item->hsn_sac ?: $product->hsn_sac);
        $w->writeElement('GSTOVRDNTAXABILITY', TallyMasters::taxability((string) $item->gst_rate));
        $w->writeElement('ISDEEMEDPOSITIVE', $debit);
        $w->writeElement('RATE', $rate->strippedOfTrailingZeros()->toScale(2, RoundingMode::HalfUp).'/'.$unit);
        if (Money::of($item->discount_pct)->isPositive()) {
            $w->writeElement('DISCOUNT', ' '.Money::of($item->discount_pct)->strippedOfTrailingZeros());
        }
        $w->writeElement('AMOUNT', Money::str($amount));
        $w->writeElement('ACTUALQTY', $quantity);
        $w->writeElement('BILLEDQTY', $quantity);
        $w->startElement('BATCHALLOCATIONS.LIST');
        $w->writeElement('GODOWNNAME', 'Main Location');
        $w->writeElement('BATCHNAME', 'Primary Batch');
        $w->writeElement('AMOUNT', Money::str($amount));
        $w->writeElement('ACTUALQTY', $quantity);
        $w->writeElement('BILLEDQTY', $quantity);
        $w->endElement();
        $w->startElement('ACCOUNTINGALLOCATIONS.LIST');
        $w->writeElement('LEDGERNAME', $ledgerName);
        $w->writeElement('ISDEEMEDPOSITIVE', $debit);
        $w->writeElement('AMOUNT', Money::str($amount));
        $w->endElement();
        TallyMasters::writeRateDetails($w, (string) $item->gst_rate);
        $w->endElement();
    }

    /** Tally's name for one of our ledgers; a ledger Tally does not have is added to the masters. */
    private function ledgerName(Ledger $ledger): string
    {
        $chosen = $ledger->system_key !== null ? $this->connection->setting('ledgers.'.$ledger->system_key) : null;
        if ($chosen !== null) {
            return (string) $chosen;
        }
        $linked = TallyLink::query()->where('connection_id', $this->connection->id)->where('kind', TallyLink::LEDGER)->where('record_id', $ledger->id)->orderBy('id')->value('name');
        if ($linked !== null) {
            return (string) $linked;
        }
        $name = TallyMasters::clean($ledger->name);
        if (! isset($this->written['ledger:'.$ledger->id])) {
            $this->written['ledger:'.$ledger->id] = true;
            $ledger->loadMissing('state');
            $this->masters->writeGroupsFor($this->new, [$ledger]);
            $this->masters->writeLedger($this->new, $ledger, $this->company->books_begin_date->format('Ymd'));
        }

        return $name;
    }

    /** @return array{0: string, 1: string} Tally's name and unit for the item; both are added to the masters when new */
    private function itemName(VoucherItem $item): array
    {
        /** @var Product $product */
        $product = $item->product;
        $link = TallyLink::query()->where('connection_id', $this->connection->id)->where('kind', TallyLink::ITEM)->where('record_id', $product->id)->first();
        if ($link !== null) {
            return [(string) $link->name, (string) $link->type];
        }
        $unit = $product->unit ?? $item->unit;
        $known = $unit !== null ? TallyLink::query()->where('connection_id', $this->connection->id)->where('kind', TallyLink::UNIT)->where('record_id', $unit->id)->value('name') : null;
        $unitName = $known ?? $this->names->find(TallyLink::UNIT, TallyMasters::unitName($unit))->name ?? TallyMasters::unitName($unit);
        $name = TallySalesXml::stockItemName($product);
        if (! isset($this->written['item:'.$product->id])) {
            $this->written['item:'.$product->id] = true;
            if ($known === null && $this->names->find(TallyLink::UNIT, $unitName) === null && ! isset($this->written['unit:'.$unitName])) {
                $this->written['unit:'.$unitName] = true;
                $this->masters->writeUnit($this->new, $unitName, $unit);
            }
            $this->masters->writeStockItem($this->new, $name, $product, $unitName, (string) $product->hsn_sac, (string) $product->gst_rate, $this->company->books_begin_date->format('Ymd'));
        }

        return [$name, $unitName];
    }

    private function standsForLedger(Product $product): bool
    {
        return TallyLink::query()->where('connection_id', $this->connection->id)->where('kind', TallyLink::ITEM)
            ->where('record_id', $product->id)->where('type', MasterApplier::LEDGER_ITEM)->exists();
    }

    /** A voucher type of our own, numbered by hand, so Tally never renumbers our bills. */
    private function voucherType(string $name, string $parent): void
    {
        $w = $this->new;
        TallyMasters::message($w, function () use ($w, $name, $parent): void {
            $w->startElement('VOUCHERTYPE');
            $w->writeAttribute('NAME', $name);
            $w->writeAttribute('ACTION', 'Create');
            $w->writeElement('PARENT', $parent);
            $w->writeElement('MAILINGNAME', $name);
            $w->writeElement('NUMBERINGMETHOD', 'Manual');
            $w->writeElement('PREVENTDUPLICATES', 'Yes');
            $w->writeElement('ISACTIVE', 'Yes');
            $w->startElement('LANGUAGENAME.LIST');
            TallyMasters::nameList($w, $name);
            $w->writeElement('LANGUAGEID', ' 1033');
            $w->endElement();
            $w->endElement();
        });
    }

    private static function writer(): XMLWriter
    {
        $w = new XMLWriter;
        $w->openMemory();

        return $w;
    }
}
