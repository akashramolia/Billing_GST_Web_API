<?php

declare(strict_types=1);

namespace App\Domain\TallySync;

use App\Domain\Accounting\ItemInput;
use App\Domain\Accounting\MirrorFigures;
use App\Domain\Accounting\PostingEngine;
use App\Domain\Accounting\VoucherInput;
use App\Domain\Exceptions\DomainException;
use App\Enums\BillRefType;
use App\Enums\GroupNature;
use App\Enums\VoucherType;
use App\Models\BillReference;
use App\Models\Company;
use App\Models\Product;
use App\Models\TallyConnection;
use App\Models\TallyLink;
use App\Models\Voucher;
use App\Support\Money;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

/**
 * A voucher read from Tally as input for VoucherService, with every ledger getting the amount Tally gave it.
 * What our voucher types cannot hold (contra, a receipt with bank charges) becomes a journal with the same entries.
 *
 * @phpstan-import-type TallyVoucher from VoucherReader
 * @phpstan-import-type Entry from VoucherReader
 */
final class VoucherMapper
{
    /** GST rates seen on Indian bills; a rate worked out from amounts is taken to the nearest of these. */
    private const RATES = ['0.10', '0.25', '1', '1.5', '3', '5', '6', '7.5', '12', '18', '28', '40'];

    public function __construct(
        private readonly TallyConnection $connection,
        private readonly Company $company,
        private readonly TallyNames $names,
        private readonly MasterApplier $masters,
        private readonly PostingEngine $posting,
    ) {}

    /** @param TallyVoucher $v */
    public function map(array $v, ?Voucher $existing = null): VoucherInput
    {
        $kind = $this->names->voucherKind($v['type']);
        $type = VoucherType::tryFrom((string) $kind) ?? VoucherType::Journal;
        foreach ($v['entries'] as $e) {
            if ($this->names->ledger($e['ledger']) === null) {
                throw new DomainException("Ledger \"{$e['ledger']}\" has not come from Tally yet.", 'LEDGER_MISSING');
            }
        }

        $in = match (true) {
            $type->hasItems() => $this->bill($type, $v),
            $type !== VoucherType::Journal => $this->cash($type, $v, $existing),
            default => null,
        };

        return $in ?? $this->journal($v, $existing);
    }

    /** Sales, purchase, credit note or debit note. Null when it does not have the shape of a bill. @param TallyVoucher $v */
    private function bill(VoucherType $type, array $v): ?VoucherInput
    {
        $sign = in_array($type, [VoucherType::Sales, VoucherType::DebitNote], true) ? 1 : -1;
        $partyName = $this->partyName($v);
        if ($partyName === null) {
            return null;
        }
        $party = $this->names->ledger($partyName);
        $total = $round = BigDecimal::zero();
        $tax = ['cgst' => BigDecimal::zero(), 'sgst' => BigDecimal::zero(), 'igst' => BigDecimal::zero()];
        /** @var array<int, BigDecimal> $rest our ledger id => what it gets on this bill, positive adds to the bill */
        $rest = [];
        foreach ($v['entries'] as $e) {
            $amount = Money::of($e['amount'])->multipliedBy($sign);
            $ledger = $this->names->ledger($e['ledger']);
            $head = MasterReader::headIn($e['ledger']) ?? $this->headOf($ledger->system_key);
            if ($ledger->id === $party->id) {
                $total = $total->minus($amount);
            } elseif ($head !== null && in_array($ledger->group_key, ['duties_taxes', 'current_liabilities', 'current_assets'], true)) {
                $tax[$head] = $tax[$head]->plus($amount);
            } elseif ($ledger->system_key === 'round_off' && $round->plus($amount)->abs()->isLessThan(1)) {
                $round = $round->plus($amount);
            } else {
                $rest[$ledger->id] = ($rest[$ledger->id] ?? BigDecimal::zero())->plus($amount);
            }
        }
        if (! $total->isPositive()) {
            return null;
        }

        $taxTotal = Money::sum($tax);
        $withItems = $v['items'] !== [];
        $lines = $withItems ? $this->itemLines($v, $sign, $rest, $taxTotal) : [];
        $rest = array_filter($rest, fn (BigDecimal $a) => ! $a->isZero());
        $note = $type === VoucherType::CreditNote || $type === VoucherType::DebitNote;
        $lines = array_merge($lines, $this->ledgerLines($rest, $lines, $taxTotal, $withItems, $note && ! $withItems));
        if ($lines === []) {
            return null;
        }

        $cash = $party->system_key === 'cash';
        $main = null;
        foreach ($lines as $line) {
            $main ??= $line->postTo;
        }
        $interstate = ! $tax['igst']->isZero();
        $state = TallyXml::state($v['place_of_supply']) ?? TallyXml::state($v['state']);
        $stateId = $state->id ?? $party->state_id ?? $this->company->state_id;
        $interstate = $interstate || ($taxTotal->isZero() && (int) $stateId !== (int) $this->company->state_id);
        $purchase = $type === VoucherType::Purchase;

        return new VoucherInput(
            type: $type,
            date: (string) $v['date'],
            items: $lines,
            partyLedgerId: $cash ? null : $party->id,
            mainLedgerId: $main,
            referenceNo: self::cut($v['reference'] ?? ($purchase ? $v['number'] : null), 50),
            referenceDate: $v['reference_date'],
            placeOfSupplyStateId: (int) $stateId,
            creditDays: $v['credit_days'],
            noteType: $note ? ($withItems ? 'item' : 'financial') : null,
            reason: $note ? (self::cut($v['narration'], 255) ?? 'Entered in Tally') : null,
            narration: self::cut($v['narration'], 1000),
            billingName: self::cut($v['buyer'] ?? $partyName, 150),
            billingAddress: self::cut($v['address'], 500),
            mirror: new MirrorFigures($interstate, Money::str($tax['cgst']), Money::str($tax['sgst']), Money::str($tax['igst']), Money::str($round)),
        );
    }

    /**
     * Stock item lines. Takes their amounts out of $rest, so what stays there are charges.
     *
     * @param  TallyVoucher  $v
     * @param  array<int, BigDecimal>  $rest
     *
     * @param-out array<int, BigDecimal> $rest
     *
     * @return list<ItemInput>
     */
    private function itemLines(array $v, int $sign, array &$rest, BigDecimal $taxTotal): array
    {
        $rows = [];
        $expected = $sum = BigDecimal::zero();
        foreach ($v['items'] as $item) {
            $amount = Money::of($item['amount'])->multipliedBy($sign);
            $ledger = $this->names->ledger($item['ledger']);
            $ledgerId = $ledger !== null ? (int) $ledger->id : array_key_first($rest);
            if ($ledgerId !== null) {
                $rest[$ledgerId] = ($rest[$ledgerId] ?? BigDecimal::zero())->minus($amount);
            }
            $link = $this->names->find(TallyLink::ITEM, $item['name']);
            $product = $link?->record_id !== null ? Product::query()->find($link->record_id) : null;
            if ($product === null) {
                throw new DomainException("Item \"{$item['name']}\" has not come from Tally yet.", 'ITEM_MISSING');
            }
            [$qty, $rate] = $this->quantity($item, $link->type, $amount);
            $gst = $taxTotal->isZero() ? '0' : ($item['gst_rate'] ?? (string) $product->gst_rate);
            $rows[] = compact('item', 'amount', 'ledgerId', 'product', 'qty', 'rate', 'gst');
            $sum = $sum->plus($amount);
            $expected = $expected->plus($amount->multipliedBy(Money::of($gst))->dividedBy(100, 4, RoundingMode::HalfUp));
        }

        // Rates that do not explain the tax: when one rate for the whole bill does, use that.
        $off = $expected->minus($taxTotal)->abs()->isGreaterThan(1);
        $charges = array_filter($rest, fn (BigDecimal $a) => ! $a->isZero());
        $overall = $off && $charges === [] ? self::nearestRate($taxTotal, $sum, '0.2') : null;

        $lines = [];
        foreach ($rows as $r) {
            if (! $r['qty']->isPositive() && $r['ledgerId'] !== null) {
                // An amount without a quantity moves no stock.
                if (! $r['amount']->isZero()) {
                    $ledger = $this->names->ledgerById($r['ledgerId']);
                    $lines[] = $this->serviceLine($r['ledgerId'], $ledger->name, $r['amount'], $overall ?? $r['gst'], $r['item']['name']);
                }

                continue;
            }
            $discount = Money::of($r['item']['discount']);
            $listed = $r['qty']->multipliedBy(Money::of($r['rate']))->multipliedBy(Money::of(100)->minus($discount))->dividedBy(100, 4, RoundingMode::HalfUp);
            $fits = $listed->minus($r['amount'])->abs()->isLessThanOrEqualTo(1) && $discount->isLessThanOrEqualTo(100);
            $lines[] = new ItemInput(
                productId: $r['product']->id,
                description: self::cut($r['item']['description'], 255),
                qty: Money::str($r['qty'], 3),
                rate: $fits ? Money::str($r['rate'], 4) : (string) $r['amount']->dividedBy($r['qty'], 4, RoundingMode::HalfUp),
                discountPct: $fits ? Money::str($discount) : '0',
                gstRate: Money::str($overall ?? $r['gst']),
                hsnSac: $r['item']['hsn'] !== null && strlen($r['item']['hsn']) <= 8 ? $r['item']['hsn'] : null,
                taxable: Money::str($r['amount']),
                postTo: $r['ledgerId'],
            );
        }

        return $lines;
    }

    /**
     * Everything that is not a stock item: services on a bill without items, and charges on a bill with them.
     *
     * @param  array<int, BigDecimal>  $rest
     * @param  list<ItemInput>  $itemLines
     * @return list<ItemInput>
     */
    private function ledgerLines(array $rest, array $itemLines, BigDecimal $taxTotal, bool $withItems, bool $financial): array
    {
        $itemTax = Money::sum(array_map(fn (ItemInput $l) => Money::of($l->taxable)->multipliedBy(Money::of($l->gstRate))->dividedBy(100, 4, RoundingMode::HalfUp), $itemLines));
        $left = $taxTotal->minus($itemTax);
        // What a bill without stock items is for: services, expenses, and a machine or a laptop bought on a purchase entry.
        $nature = fn (int $id) => $this->names->ledgerById($id)->nature;
        $trading = array_filter($rest, fn (int $id) => in_array($nature($id), [GroupNature::Income->value, GroupNature::Expense->value], true), ARRAY_FILTER_USE_KEY);
        $assets = array_filter($rest, fn (int $id) => $this->names->isFixedAsset($id), ARRAY_FILTER_USE_KEY);
        if ($trading === [] && $assets === [] && ! $withItems) {
            $assets = array_filter($rest, fn (int $id) => $nature($id) === GroupNature::Asset->value && $this->names->ledgerById($id)->group_key === null, ARRAY_FILTER_USE_KEY);
        }
        $rates = $left->abs()->isGreaterThan('0.50') ? self::explain($left, [$trading, $trading + $assets, $assets]) : null;
        $lineIds = $withItems ? ($rates ?? []) : $trading + $assets;

        $lines = [];
        foreach ($rest as $id => $amount) {
            $name = $this->names->ledgerById($id)->name;
            $own = preg_match('/(\d+(?:\.\d+)?)\s*%/', $name, $m) ? $m[1] : null;
            $gst = $taxTotal->isZero() ? '0' : ($rates !== null ? ($rates[$id] ?? '0') : ($withItems ? '0' : ($own ?? '0')));
            if ($financial) {
                $lines[] = new ItemInput(ledgerId: $id, description: $name, amount: Money::str($amount), gstRate: Money::str(isset($lineIds[$id]) ? $gst : '0'));
            } elseif (isset($lineIds[$id])) {
                $lines[] = $this->serviceLine($id, $name, $amount, $gst, null);
            } else {
                // Freight without GST, TDS, cess: part of the total, not of the taxable value.
                $lines[] = new ItemInput(ledgerId: $id, description: $name, amount: Money::str($amount));
            }
        }

        return $lines;
    }

    private function serviceLine(int $ledgerId, string $ledgerName, BigDecimal $amount, string $gst, ?string $description): ItemInput
    {
        return new ItemInput(
            productId: $this->masters->ledgerItem($this->connection, $ledgerId, $ledgerName, Money::str($gst)),
            description: $description, qty: '1', rate: Money::str($amount), gstRate: Money::str($gst), taxable: Money::str($amount), postTo: $ledgerId,
        );
    }

    /** One cash or bank ledger against ledgers on the other side; anything else is a journal. @param TallyVoucher $v */
    private function cash(VoucherType $type, array $v, ?Voucher $existing): ?VoucherInput
    {
        $receipt = $type === VoucherType::Receipt;
        $own = $others = [];
        foreach ($v['entries'] as $e) {
            $debit = Money::of($e['amount'])->isNegative();
            $debit === $receipt ? $own[] = $e : $others[] = $e;
        }
        $bank = count($own) === 1 ? $this->names->ledger($own[0]['ledger']) : null;
        if ($bank === null || $others === [] || ! in_array($bank->group_key, ['cash_in_hand', 'bank_accounts'], true)) {
            return null;
        }
        $mode = mb_strtolower((string) $own[0]['mode']);

        return new VoucherInput(
            type: $type,
            date: (string) $v['date'],
            items: array_map(fn (array $e) => new ItemInput(
                ledgerId: $this->names->ledger($e['ledger'])->id, amount: Money::str(Money::of($e['amount'])->abs()), allocations: $this->allocations($e, $existing),
            ), $others),
            cashBankLedgerId: $bank->id,
            referenceNo: self::cut($v['reference'], 50),
            paymentMode: match (true) {
                $bank->group_key === 'cash_in_hand' => 'cash',
                str_contains($mode, 'cheque') => 'cheque',
                str_contains($mode, 'upi') => 'upi',
                default => 'bank',
            },
            chequeNo: self::cut($own[0]['cheque_no'], 20),
            chequeDate: $own[0]['cheque_date'],
            narration: self::cut($v['narration'], 1000),
        );
    }

    /** @param TallyVoucher $v */
    private function journal(array $v, ?Voucher $existing): VoucherInput
    {
        return new VoucherInput(
            type: VoucherType::Journal,
            date: (string) $v['date'],
            items: array_map(fn (array $e) => new ItemInput(
                ledgerId: $this->names->ledger($e['ledger'])->id,
                amount: Money::str(Money::of($e['amount'])->abs()),
                drCr: Money::of($e['amount'])->isNegative() ? 'dr' : 'cr',
                allocations: $this->allocations($e, $existing),
            ), $v['entries']),
            narration: self::cut($v['narration'], 1000),
        );
    }

    /**
     * Bill-wise details. A bill we do not know, or know with less pending, counts as "on account" for the difference.
     *
     * @param  Entry  $e
     * @return list<array{type: string, bill_reference_id?: int, amount: string}>
     */
    private function allocations(array $e, ?Voucher $existing): array
    {
        $out = [];
        $ledgerId = $this->names->ledger($e['ledger'])->id;
        $room = Money::of($e['amount'])->abs();
        $negative = Money::of($e['amount'])->isNegative();
        $onAccount = BigDecimal::zero();
        $taken = [];
        foreach ($e['bills'] as $b) {
            $amount = Money::of($b['amount']);
            if ($amount->isNegative() !== $negative) {
                continue;
            }
            $amount = BigDecimal::min($amount->abs(), $room);
            $room = $room->minus($amount);
            $kind = mb_strtolower($b['type']);
            if (str_starts_with($kind, 'agst')) {
                $bill = BillReference::query()->where('ledger_id', $ledgerId)->where('ref_type', BillRefType::New->value)->where('bill_no', $b['name'])->latest('bill_date')->first();
                if ($bill !== null) {
                    $pending = $this->posting->outstanding($bill)->minus($taken[$bill->id] ?? 0);
                    if ($existing !== null) {
                        $pending = $pending->plus(Money::of((string) BillReference::query()->where('voucher_id', $existing->id)->where('against_id', $bill->id)->sum('amount')));
                    }
                    $part = BigDecimal::min($amount, BigDecimal::max($pending, 0));
                    if ($part->isPositive()) {
                        $out[] = ['type' => 'against', 'bill_reference_id' => $bill->id, 'amount' => Money::str($part)];
                        $taken[$bill->id] = Money::of($taken[$bill->id] ?? 0)->plus($part);
                    }
                    $amount = $amount->minus($part);
                }
            } elseif ((str_starts_with($kind, 'new') || str_starts_with($kind, 'advance')) && $amount->isPositive()) {
                $out[] = ['type' => 'advance', 'amount' => Money::str($amount)];

                continue;
            }
            $onAccount = $onAccount->plus($amount);
        }
        if ($onAccount->isPositive()) {
            $out[] = ['type' => 'on_account', 'amount' => Money::str($onAccount)];
        }

        return $out;
    }

    /**
     * Quantity in the item's own unit, and the rate for it. "2 Box = 24 Nos" is 24 for an item kept in Nos.
     *
     * @param  array<string, mixed>  $item
     * @return array{0: BigDecimal, 1: string}
     */
    private function quantity(array $item, ?string $unit, BigDecimal $amount): array
    {
        $quantities = $item['quantities'];
        $first = Money::of($quantities[0][0] ?? '0');
        foreach (array_slice($quantities, 1) as [$q, $u]) {
            if ($unit !== null && $u !== null && TallyXml::key($u) === TallyXml::key($unit) && Money::of($q)->isPositive()) {
                return [Money::of($q), (string) $amount->dividedBy(Money::of($q), 4, RoundingMode::HalfUp)];
            }
        }
        $rate = $item['rate'] ?? ($first->isPositive() ? (string) $amount->dividedBy($first, 4, RoundingMode::HalfUp) : '0');

        return [$first, ltrim($rate, '-')];
    }

    /** @param TallyVoucher $v */
    private function partyName(array $v): ?string
    {
        $flagged = array_values(array_unique(array_column(array_filter($v['entries'], fn ($e) => $e['party']), 'ledger')));
        foreach ($flagged as $name) {
            if ($v['party'] !== null && TallyXml::key($name) === TallyXml::key($v['party'])) {
                return $name;
            }
        }

        return count($flagged) === 1 ? $flagged[0] : null;
    }

    private function headOf(?string $systemKey): ?string
    {
        return $systemKey !== null && preg_match('/^(?:in|out)put_([cis]gst)$/', $systemKey, $m) ? $m[1] : null;
    }

    /**
     * Which of these sets of ledgers the GST is on: the one whose amounts at one known rate come closest to the tax.
     * The first set wins when others are no better than a rupee.
     *
     * @param  list<array<int, BigDecimal>>  $sets  our ledger id => amount
     * @return array<int, string>|null our ledger id => GST rate, for the ledgers of that set
     */
    private static function explain(BigDecimal $tax, array $sets): ?array
    {
        $best = $bestGap = null;
        foreach ($sets as $set) {
            $rate = self::nearestRate($tax, Money::sum($set), '0.5');
            if ($rate === null) {
                continue;
            }
            $gap = Money::sum($set)->multipliedBy($rate)->dividedBy(100, 4, RoundingMode::HalfUp)->minus($tax)->abs();
            if ($bestGap === null || $gap->plus(1)->isLessThan($bestGap)) {
                [$best, $bestGap] = [array_map(fn () => $rate, $set), $gap];
            }
        }

        return $best;
    }

    private static function nearestRate(BigDecimal $tax, BigDecimal $on, string $within): ?string
    {
        if ($on->isZero()) {
            return null;
        }
        $rate = $tax->multipliedBy(100)->dividedBy($on, 4, RoundingMode::HalfUp);
        $best = null;
        foreach (self::RATES as $known) {
            $gap = $rate->minus($known)->abs();
            if ($gap->isLessThanOrEqualTo($within) && ($best === null || $gap->isLessThan($best[1]))) {
                $best = [$known, $gap];
            }
        }

        return $best[0] ?? null;
    }

    private static function cut(?string $text, int $max): ?string
    {
        return $text === null || $text === '' ? null : mb_substr($text, 0, $max);
    }
}
