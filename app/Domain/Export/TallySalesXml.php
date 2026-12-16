<?php

declare(strict_types=1);

namespace App\Domain\Export;

use App\Enums\SystemLedger;
use App\Enums\VoucherType;
use App\Models\Company;
use App\Models\Ledger;
use App\Models\Product;
use App\Models\Unit;
use App\Models\Voucher;
use App\Models\VoucherItem;
use App\Support\Money;
use App\Support\Tenancy\CurrentCompany;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use XMLWriter;

/**
 * Sales invoices as a Tally import XML file (module 20, "Export sales to Tally"), laid out like Tally's own sales
 * export: ENVELOPE / IMPORTDATA / REQUESTDATA, one TALLYMESSAGE per master and per VOUCHER (Item Invoice view).
 *
 * - Masters the vouchers need come first (units, custom groups, ledgers, stock items), without opening balances.
 * - Each voucher is built from its posted ledger entries, so it balances to the paisa exactly as in our books:
 *   product lines become inventory entries allocated to the sales ledger, the rest (party, taxes, round off and any
 *   line without a product) become ledger entries. Debit amounts are negative, credit positive (Tally's sign).
 * - Cancelled invoices are left out. No SVCURRENTCOMPANY, so Tally imports into whichever company is open.
 * - The file is UTF-16 LE with a BOM and CRLF line ends, like Tally's own XML export.
 */
final class TallySalesXml
{
    public function __construct(private readonly CurrentCompany $current, private readonly TallyMasters $masters) {}

    /** Posted sales invoices of the current company in the date range, oldest first. @return \Illuminate\Database\Eloquent\Collection<int, Voucher> */
    public function vouchers(Company $company, CarbonImmutable $from, CarbonImmutable $to)
    {
        return $this->current->runAs($company, fn () => Voucher::query()
            ->ofType(VoucherType::Sales)->posted()
            ->whereBetween('date', [$from->toDateString(), $to->toDateString()])
            ->with(['items.product.unit', 'items.unit', 'entries', 'placeOfSupply'])
            ->orderBy('date')->orderBy('number_seq')->orderBy('id')
            ->get());
    }

    /** Bytes of the file to download (UTF-16 LE with BOM, CRLF). */
    public function file(Company $company, CarbonImmutable $from, CarbonImmutable $to, string $voucherTypeName = 'Sales'): string
    {
        $xml = str_replace(["\r\n", "\n"], ["\n", "\r\n"], $this->xml($company, $from, $to, $voucherTypeName));

        return "\xFF\xFE".mb_convert_encoding($xml, 'UTF-16LE', 'UTF-8');
    }

    public function fileName(Company $company, CarbonImmutable $from, CarbonImmutable $to): string
    {
        $name = trim((string) preg_replace('/[^A-Za-z0-9]+/', '-', $company->name), '-');

        return 'Tally-Sales-'.($name !== '' ? $name : 'Company').'-'.$from->format('Y-m-d').'-to-'.$to->format('Y-m-d').'.xml';
    }

    /** The XML as a UTF-8 string. */
    public function xml(Company $company, CarbonImmutable $from, CarbonImmutable $to, string $voucherTypeName = 'Sales'): string
    {
        $vouchers = $this->vouchers($company, $from, $to);

        $xml = $this->current->runAs($company, function () use ($company, $vouchers, $voucherTypeName): string {
            $this->masters->load();
            $applicableFrom = $company->books_begin_date->format('Ymd');
            $cash = (int) Ledger::query()->where('system_key', SystemLedger::Cash->value)->value('id');
            $salesLedger = (int) Ledger::query()->where('system_key', SystemLedger::Sales->value)->value('id');

            $ledgerIds = $vouchers->flatMap(fn (Voucher $v) => $v->entries->pluck('ledger_id')->push($v->party_ledger_id ?? $cash))->unique()->filter()->values();
            $ledgers = Ledger::withTrashed()->with('state')->whereIn('id', $ledgerIds)->get()->keyBy('id');

            $w = new XMLWriter;
            $w->openMemory();
            $w->setIndent(true);
            $w->setIndentString(' ');
            $w->startElement('ENVELOPE');
            $w->startElement('HEADER');
            $w->writeElement('TALLYREQUEST', 'Import Data');
            $w->endElement();
            $w->startElement('BODY');
            $w->startElement('IMPORTDATA');
            $w->startElement('REQUESTDESC');
            $w->writeElement('REPORTNAME', 'All Masters');
            $w->endElement();
            $w->startElement('REQUESTDATA');

            $this->writeMasters($w, $vouchers, $ledgers->values(), $applicableFrom);
            foreach ($vouchers as $voucher) {
                $this->writeVoucher($w, $company, $voucher, $ledgers->all(), $voucher->main_ledger_id ?? $salesLedger, $cash, $voucherTypeName);
            }

            $w->endElement(); // REQUESTDATA
            $w->endElement(); // IMPORTDATA
            $w->endElement(); // BODY
            $w->endElement(); // ENVELOPE

            return $w->outputMemory();
        });

        return str_replace(TallyMasters::TALLY_CHR4, '&#4;', $xml);
    }

    /**
     * @param  Collection<int, Voucher>  $vouchers
     * @param  Collection<int, Ledger>  $ledgers
     */
    private function writeMasters(XMLWriter $w, $vouchers, $ledgers, string $applicableFrom): void
    {
        /** @var array<string, Unit|null> $units */
        $units = [];
        /** @var array<string, array{0: Product, 1: string, 2: VoucherItem}> $items */
        $items = [];
        foreach ($vouchers as $voucher) {
            foreach ($voucher->items as $item) {
                if ($item->product === null) {
                    continue;
                }
                $unit = $item->product->unit ?? $item->unit;
                $units[TallyMasters::unitName($unit)] ??= $unit;
                $items[self::stockItemName($item->product)] ??= [$item->product, TallyMasters::unitName($unit), $item];
            }
        }

        foreach ($units as $name => $unit) {
            $this->masters->writeUnit($w, $name, $unit);
        }
        $this->masters->writeGroupsFor($w, $ledgers);
        foreach ($ledgers as $ledger) {
            $this->masters->writeLedger($w, $ledger, $applicableFrom);
        }
        foreach ($items as $name => [$product, $unit, $item]) {
            $this->masters->writeStockItem($w, $name, $product, $unit, (string) ($product->hsn_sac ?: $item->hsn_sac), (string) ($product->gst_rate ?? $item->gst_rate), $applicableFrom);
        }
    }

    /** @param array<int, Ledger> $ledgers */
    private function writeVoucher(XMLWriter $w, Company $company, Voucher $v, array $ledgers, int $salesLedgerId, int $cashId, string $typeName): void
    {
        $partyId = (int) ($v->party_ledger_id ?? $cashId);
        $party = $ledgers[$partyId] ?? null;
        $partyName = TallyMasters::clean((string) $party?->name);
        $buyer = TallyMasters::clean((string) ($v->billing_name ?: $partyName));
        $gstin = TallyMasters::clean((string) $v->billing_gstin);
        $pos = TallyMasters::stateName($v->placeOfSupply?->name);
        $partyState = TallyMasters::stateName($party?->state?->name) ?? $pos;
        $companyState = TallyMasters::stateName($company->state?->name);
        $date = $v->date->format('Ymd');
        $guid = 'aristo-'.$company->id.'-sales-'.$v->id;
        $salesLedgerName = TallyMasters::clean((string) ($ledgers[$salesLedgerId]->name ?? 'Sales'));

        // Net per ledger from the posting, credit positive: Tally's sign.
        /** @var array<int, BigDecimal> $net */
        $net = [];
        foreach ($v->entries->sortBy('line_no') as $e) {
            $net[$e->ledger_id] = ($net[$e->ledger_id] ?? BigDecimal::zero())->plus(Money::of($e->credit))->minus(Money::of($e->debit));
        }
        $productLines = $v->items->filter(fn (VoucherItem $i) => $i->product !== null);
        foreach ($productLines as $item) {
            $net[$salesLedgerId] = ($net[$salesLedgerId] ?? BigDecimal::zero())->minus(Money::of($item->taxable_amount));
        }

        TallyMasters::message($w, function () use ($w, $v, $company, $ledgers, $net, $productLines, $partyId, $party, $partyName, $buyer, $gstin, $pos, $partyState, $companyState, $date, $guid, $salesLedgerName, $typeName): void {
            $w->startElement('VOUCHER');
            $w->writeAttribute('REMOTEID', $guid);
            $w->writeAttribute('VCHTYPE', $typeName);
            $w->writeAttribute('ACTION', 'Create');
            $w->writeAttribute('OBJVIEW', 'Invoice Voucher View');
            $address = TallyMasters::addressLines($v->billing_address);
            if ($address !== []) {
                TallyMasters::list($w, 'ADDRESS', $address);
            }
            $w->writeElement('DATE', $date);
            $w->writeElement('VCHSTATUSDATE', $date);
            $w->writeElement('GUID', $guid);
            $w->writeElement('GSTREGISTRATIONTYPE', TallyMasters::registrationType($gstin));
            TallyMasters::optional($w, 'STATENAME', $partyState);
            $w->writeElement('COUNTRYOFRESIDENCE', 'India');
            TallyMasters::optional($w, 'PARTYGSTIN', $gstin);
            TallyMasters::optional($w, 'PLACEOFSUPPLY', $pos);
            TallyMasters::optional($w, 'NARRATION', $v->narration);
            $w->writeElement('VOUCHERTYPENAME', $typeName);
            $w->writeElement('PARTYNAME', $buyer);
            if ($company->isGstRegistered()) {
                TallyMasters::optional($w, 'CMPGSTIN', $company->gstin);
            }
            $w->writeElement('PARTYLEDGERNAME', $partyName);
            $w->writeElement('VOUCHERNUMBER', TallyMasters::clean($v->voucher_number));
            $w->writeElement('BASICBUYERNAME', $buyer);
            if ($company->isGstRegistered()) {
                $w->writeElement('CMPGSTREGISTRATIONTYPE', ucfirst((string) $company->gst_registration_type));
            }
            $w->writeElement('PARTYMAILINGNAME', $buyer);
            TallyMasters::optional($w, 'PARTYPINCODE', $party?->pincode);
            $w->writeElement('CONSIGNEEMAILINGNAME', $buyer);
            TallyMasters::optional($w, 'CONSIGNEESTATENAME', $partyState);
            TallyMasters::optional($w, 'CMPGSTSTATE', $companyState);
            $w->writeElement('CONSIGNEECOUNTRYNAME', 'India');
            $w->writeElement('BASICBASEPARTYNAME', $partyName);
            $w->writeElement('PERSISTEDVIEW', 'Invoice Voucher View');
            $w->writeElement('VCHENTRYMODE', 'Item Invoice');
            $w->writeElement('ISINVOICE', 'Yes');
            $w->writeElement('ISREVERSECHARGEAPPLICABLE', TallyMasters::yes((bool) $v->reverse_charge));
            $w->writeElement('EFFECTIVEDATE', $date);

            foreach ($productLines as $item) {
                $this->writeInventoryEntry($w, $item, $salesLedgerName);
            }

            // Party first, then the rest in posting order.
            $order = array_unique(array_merge([$partyId], array_keys($net)));
            foreach ($order as $ledgerId) {
                $amount = $net[$ledgerId] ?? BigDecimal::zero();
                if ($amount->isZero()) {
                    continue;
                }
                $isParty = $ledgerId === $partyId;
                $w->startElement('LEDGERENTRIES.LIST');
                $w->writeElement('LEDGERNAME', TallyMasters::clean((string) ($ledgers[$ledgerId]->name ?? '')));
                $w->writeElement('ISDEEMEDPOSITIVE', TallyMasters::yes($amount->isNegative()));
                $w->writeElement('ISPARTYLEDGER', TallyMasters::yes($isParty));
                $w->writeElement('ISLASTDEEMEDPOSITIVE', TallyMasters::yes($amount->isNegative()));
                $w->writeElement('AMOUNT', self::amount($amount));
                if ($isParty && $party !== null && $party->maintain_bill_by_bill && $party->party_type !== null) {
                    $w->startElement('BILLALLOCATIONS.LIST');
                    $w->writeElement('NAME', TallyMasters::clean($v->voucher_number));
                    $w->writeElement('BILLTYPE', 'New Ref');
                    if ((int) $v->credit_days > 0) {
                        $w->writeElement('BILLCREDITPERIOD', (int) $v->credit_days.' Days');
                    }
                    $w->writeElement('AMOUNT', self::amount($amount));
                    $w->endElement();
                }
                $w->endElement();
            }

            $w->endElement(); // VOUCHER
        });
    }

    private function writeInventoryEntry(XMLWriter $w, VoucherItem $item, string $salesLedgerName): void
    {
        /** @var Product $product */
        $product = $item->product;
        $name = self::stockItemName($product);
        $unit = TallyMasters::unitName($product->unit ?? $item->unit);
        $qty = Money::of($item->qty);
        $amount = Money::of($item->taxable_amount);
        $rate = $qty->isZero() ? BigDecimal::zero() : $amount->dividedBy($qty, 2, RoundingMode::HalfUp);
        $qtyText = ' '.$qty->strippedOfTrailingZeros()->__toString().' '.$unit;
        $hsn = TallyMasters::clean((string) ($item->hsn_sac ?: $product->hsn_sac));

        $w->startElement('ALLINVENTORYENTRIES.LIST');
        $w->writeElement('STOCKITEMNAME', $name);
        $w->writeElement('GSTOVRDNTAXABILITY', TallyMasters::taxability((string) $item->gst_rate));
        $w->writeElement('GSTSOURCETYPE', 'Stock Item');
        $w->writeElement('GSTITEMSOURCE', $name);
        $w->writeElement('HSNSOURCETYPE', 'Stock Item');
        $w->writeElement('HSNITEMSOURCE', $name);
        $w->writeElement('GSTOVRDNTYPEOFSUPPLY', TallyMasters::typeOfSupply($product));
        $w->writeElement('GSTRATEINFERAPPLICABILITY', 'As per Masters/Company');
        TallyMasters::optional($w, 'GSTHSNNAME', $hsn);
        $w->writeElement('GSTHSNINFERAPPLICABILITY', 'As per Masters/Company');
        $w->writeElement('ISDEEMEDPOSITIVE', 'No');
        $w->writeElement('RATE', $rate->toScale(2)->__toString().'/'.$unit);
        $w->writeElement('AMOUNT', self::amount($amount));
        $w->writeElement('ACTUALQTY', $qtyText);
        $w->writeElement('BILLEDQTY', $qtyText);
        $w->startElement('BATCHALLOCATIONS.LIST');
        $w->writeElement('GODOWNNAME', 'Main Location');
        $w->writeElement('BATCHNAME', 'Primary Batch');
        $w->writeElement('AMOUNT', self::amount($amount));
        $w->writeElement('ACTUALQTY', $qtyText);
        $w->writeElement('BILLEDQTY', $qtyText);
        $w->endElement();
        $w->startElement('ACCOUNTINGALLOCATIONS.LIST');
        $w->writeElement('LEDGERNAME', $salesLedgerName);
        $w->writeElement('ISDEEMEDPOSITIVE', 'No');
        $w->writeElement('AMOUNT', self::amount($amount));
        $w->endElement();
        TallyMasters::writeRateDetails($w, (string) $item->gst_rate);
        $w->endElement();
    }

    public static function stockItemName(Product $product): string
    {
        $name = TallyMasters::clean($product->name);

        return $name !== '' ? $name : 'Item '.$product->id;
    }

    private static function amount(BigDecimal $value): string
    {
        return (string) Money::round2($value);
    }
}
