<?php

declare(strict_types=1);

namespace App\Domain\Accounting;

use App\Domain\Exceptions\DomainException;
use App\Domain\Inventory\FifoStockService;
use App\Enums\BillRefType;
use App\Enums\DrCr;
use App\Enums\SystemLedger;
use App\Enums\VoucherType;
use App\Models\BillReference;
use App\Models\Ledger;
use App\Models\LedgerEntry;
use App\Models\Product;
use App\Models\StockMovement;
use App\Models\Voucher;
use App\Support\Money;
use App\Support\Tenancy\CurrentCompany;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

/**
 * The only writer of ledger_entries, stock_movements and bill_references (RULES B2).
 * Posting rules: docs/modules/10-voucher-engine.md.
 */
final class PostingEngine
{
    /** @var array<string, int> */
    private array $systemIds = [];

    public function __construct(private readonly FifoStockService $fifo) {}

    /** Write entries, stock movements and bill references for a saved voucher. */
    public function post(Voucher $voucher): void
    {
        $voucher->loadMissing('items', 'party');
        // Challans, proformas and stock vouchers never touch the accounts (module 26).
        if ($voucher->voucher_type->isMemo()) {
            $this->postStock($voucher);

            return;
        }
        $lines = $this->buildEntries($voucher);

        $dr = Money::sum(array_map(fn ($l) => $l[1], array_filter($lines, fn ($l) => $l[2] === DrCr::Dr)));
        $cr = Money::sum(array_map(fn ($l) => $l[1], array_filter($lines, fn ($l) => $l[2] === DrCr::Cr)));
        if (! $dr->isEqualTo($cr) || $dr->isZero()) {
            throw DomainException::unbalanced(Money::format($dr), Money::format($cr));
        }

        $rows = [];
        foreach ($lines as $i => [$ledgerId, $amount, $side]) {
            if ($amount->isZero()) {
                continue;
            }
            $rows[] = [
                'company_id' => $voucher->company_id,
                'financial_year_id' => $voucher->financial_year_id,
                'voucher_id' => $voucher->id,
                'ledger_id' => $ledgerId,
                'date' => $voucher->date->toDateString(),
                'debit' => $side === DrCr::Dr ? Money::str($amount) : '0.00',
                'credit' => $side === DrCr::Cr ? Money::str($amount) : '0.00',
                'line_no' => $i + 1,
            ];
        }
        LedgerEntry::query()->insert($rows);

        $this->postStock($voucher);
        $this->postBills($voucher);
    }

    /**
     * Remove postings. $keepBills keeps the voucher's own "new" bill (edit flow) so
     * receipts already adjusted against it stay linked.
     */
    public function unpost(Voucher $voucher, bool $keepBills = false): void
    {
        LedgerEntry::query()->where('voucher_id', $voucher->id)->delete();

        $this->unpostStock($voucher);

        $own = BillReference::query()->where('voucher_id', $voucher->id);
        if ($keepBills) {
            (clone $own)->where('ref_type', '!=', BillRefType::New->value)->delete();

            return;
        }

        $newIds = (clone $own)->where('ref_type', BillRefType::New->value)->pluck('id');
        if ($newIds->isNotEmpty() && BillReference::query()->whereIn('against_id', $newIds)->where('voucher_id', '!=', $voucher->id)->exists()) {
            throw new DomainException('Payments or notes are adjusted against this bill. Remove those adjustments first.', 'BILL_HAS_ADJUSTMENTS');
        }
        (clone $own)->whereNotNull('against_id')->delete();
        (clone $own)->delete();
    }

    /** Takes back only the stock movements of a voucher: a challan whose goods are now moved by its invoice. */
    public function unpostStock(Voucher $voucher): void
    {
        $productIds = StockMovement::query()->where('voucher_id', $voucher->id)->pluck('product_id')->unique()->all();
        StockMovement::query()->where('voucher_id', $voucher->id)->delete();
        foreach (Product::withTrashed()->whereIn('id', $productIds)->get() as $product) {
            $this->fifo->rebuild($product, true);
        }
    }

    /** @return list<array{0: int, 1: BigDecimal, 2: DrCr}> */
    public function buildEntries(Voucher $v): array
    {
        $type = $v->voucher_type;
        $lines = [];
        $add = function (int $ledgerId, BigDecimal $amount, DrCr $side) use (&$lines): void {
            if ($amount->isNegative()) {
                $amount = $amount->negated();
                $side = $side->opposite();
            }
            $lines[] = [$ledgerId, $amount, $side];
        };

        $party = $v->party_ledger_id ?? $this->sys(SystemLedger::Cash);
        $grand = Money::of($v->grand_total);
        $roundOff = Money::of($v->round_off);
        $cgst = Money::of($v->cgst_total);
        $sgst = Money::of($v->sgst_total);
        $igst = Money::of($v->igst_total);

        switch ($type) {
            case VoucherType::Sales:
            case VoucherType::DebitNote:
                // Party Dr; income/return + output/input tax Cr.
                $add($party, $grand, DrCr::Dr);
                foreach ($this->groupTaxableByLedger($v, $type === VoucherType::Sales ? SystemLedger::Sales : SystemLedger::PurchaseReturn) as $ledgerId => $amount) {
                    $add($ledgerId, $amount, DrCr::Cr);
                }
                $out = $type === VoucherType::Sales;
                $add($this->sys($out ? SystemLedger::OutputCgst : SystemLedger::InputCgst), $cgst, DrCr::Cr);
                $add($this->sys($out ? SystemLedger::OutputSgst : SystemLedger::InputSgst), $sgst, DrCr::Cr);
                $add($this->sys($out ? SystemLedger::OutputIgst : SystemLedger::InputIgst), $igst, DrCr::Cr);
                $add($this->sys(SystemLedger::RoundOff), $roundOff, DrCr::Cr);
                break;

            case VoucherType::Purchase:
            case VoucherType::CreditNote:
                foreach ($this->groupTaxableByLedger($v, $type === VoucherType::Purchase ? SystemLedger::Purchase : SystemLedger::SalesReturn) as $ledgerId => $amount) {
                    $add($ledgerId, $amount, DrCr::Dr);
                }
                $in = $type === VoucherType::Purchase;
                $add($this->sys($in ? SystemLedger::InputCgst : SystemLedger::OutputCgst), $cgst, DrCr::Dr);
                $add($this->sys($in ? SystemLedger::InputSgst : SystemLedger::OutputSgst), $sgst, DrCr::Dr);
                $add($this->sys($in ? SystemLedger::InputIgst : SystemLedger::OutputIgst), $igst, DrCr::Dr);
                $add($this->sys(SystemLedger::RoundOff), $roundOff, DrCr::Dr);
                $add($party, $grand, DrCr::Cr);
                break;

            case VoucherType::GstExpense:
            case VoucherType::AssetPurchase:
                // GST that can not be claimed is part of the cost (groupTaxableByLedger adds it to each line).
                foreach ($this->groupTaxableByLedger($v, SystemLedger::Purchase) as $ledgerId => $amount) {
                    $add($ledgerId, $amount, DrCr::Dr);
                }
                if ($v->itc_eligible) {
                    $add($this->sys(SystemLedger::InputCgst), $cgst, DrCr::Dr);
                    $add($this->sys(SystemLedger::InputSgst), $sgst, DrCr::Dr);
                    $add($this->sys(SystemLedger::InputIgst), $igst, DrCr::Dr);
                }
                $add($this->sys(SystemLedger::RoundOff), $roundOff, DrCr::Dr);
                $add($v->cash_bank_ledger_id ?? $party, $grand, DrCr::Cr);
                break;

            case VoucherType::Receipt:
            case VoucherType::Payment:
                $total = BigDecimal::zero();
                foreach ($v->items as $item) {
                    $amount = Money::of($item->line_total);
                    $total = $total->plus($amount);
                    $add((int) $item->ledger_id, $amount, $type === VoucherType::Receipt ? DrCr::Cr : DrCr::Dr);
                }
                $add((int) $v->cash_bank_ledger_id, $total, $type === VoucherType::Receipt ? DrCr::Dr : DrCr::Cr);
                break;

            case VoucherType::Journal:
                foreach ($v->items as $item) {
                    $add((int) $item->ledger_id, Money::of($item->line_total), DrCr::from((string) $item->dr_cr));
                }
                break;

            default:
                // Memo documents have no ledger entries.
                break;
        }

        return $lines;
    }

    /** @return array<int, BigDecimal> ledger id => taxable sum */
    private function groupTaxableByLedger(Voucher $v, SystemLedger $default): array
    {
        $defaultId = $v->main_ledger_id ?? $this->sys($default);
        $out = [];
        foreach ($v->items as $item) {
            // A line has its own ledger on notes without items and on bills brought from Tally.
            $ledgerId = $item->ledger_id ? (int) $item->ledger_id : $defaultId;
            $whole = $item->isOtherCharge($v) || ($v->voucher_type->hasLedgerLines() && ! $v->itc_eligible);
            $amount = $whole ? $item->line_total : $item->taxable_amount;
            $out[$ledgerId] = ($out[$ledgerId] ?? BigDecimal::zero())->plus(Money::of($amount));
        }

        return $out;
    }

    /** Stock movements of a voucher. A challan already billed moves nothing: its invoice does. */
    public function postStock(Voucher $v): void
    {
        $type = $v->voucher_type;
        $moves = in_array($type, [
            VoucherType::Sales, VoucherType::Purchase, VoucherType::CreditNote, VoucherType::DebitNote,
            VoucherType::DeliveryChallan, VoucherType::PurchaseChallan, VoucherType::StockJournal,
        ], true);
        if (! $moves || $v->note_type === 'financial' || $v->billed_in_id !== null || ! $v->moves_stock) {
            return;
        }
        $bought = $type === VoucherType::Purchase || $type === VoucherType::PurchaseChallan;
        $challans = $this->challanQty($v);

        $products = Product::withTrashed()->whereIn('id', $v->items->pluck('product_id')->filter())->get()->keyBy('id');
        $touched = [];
        foreach ($v->items as $item) {
            $product = $item->product_id ? $products->get($item->product_id) : null;
            if ($product === null || ! $product->isGoods()) {
                continue;
            }
            $qty = Money::of($item->qty);
            if (! $qty->isPositive()) {
                continue;
            }
            $in = $type === VoucherType::StockJournal ? $item->dr_cr === DrCr::Dr->value : $bought || $type === VoucherType::CreditNote;
            $rate = match (true) {
                $bought => Money::of($item->taxable_amount)->dividedBy($qty, 4, RoundingMode::HalfUp),
                $type === VoucherType::StockJournal && $in => Money::of($item->rate),
                default => BigDecimal::zero(),
            };
            $value = $bought ? Money::of($item->taxable_amount) : $qty->multipliedBy($rate);
            $challans[$product->id] ??= [];
            $parts = $this->splitByChallan($challans[$product->id], $qty, $v->date->toDateString());
            foreach ($parts as $n => [$date, $partQty]) {
                // The last part takes what is left of the value, so the parts add up to the bill.
                $partValue = $n === array_key_last($parts) ? $value : Money::round2($partQty->multipliedBy($rate));
                $value = $value->minus($partValue);
                StockMovement::query()->create([
                    'product_id' => $product->id,
                    'voucher_id' => $v->id,
                    'voucher_item_id' => $item->id,
                    'date' => $date,
                    'direction' => $in ? 'in' : 'out',
                    'qty' => (string) $partQty,
                    'rate' => (string) $rate,
                    'value' => Money::str($partValue),
                    'source' => $type->value,
                ]);
            }
            $touched[$product->id] = $product;
        }

        $allowNegative = (bool) $v->company->setting('allow_negative_stock');
        foreach ($touched as $product) {
            $this->fifo->rebuild($product, $allowNegative);
        }
    }

    /**
     * Goods billed from challans left (or came in) on the challan's date, not on the bill's date.
     *
     * @return array<int, list<array{0: string, 1: BigDecimal}>> product id => [date, qty] of the challans billed in $v
     */
    private function challanQty(Voucher $v): array
    {
        if ($v->voucher_type->sources() === []) {
            return [];
        }
        $out = [];
        foreach ($v->sources()->with('items')->where('voucher_type', '!=', VoucherType::Proforma->value)->get() as $challan) {
            foreach ($challan->items as $item) {
                if ($item->product_id !== null) {
                    $out[$item->product_id][] = [$challan->date->toDateString(), Money::of($item->qty)];
                }
            }
        }

        return $out;
    }

    /**
     * Takes $qty from the challan quantities (oldest first); anything more moves on the bill's own date.
     *
     * @param  list<array{0: string, 1: BigDecimal}>  $challans  what is left of them, updated
     * @return non-empty-list<array{0: string, 1: BigDecimal}>
     */
    private function splitByChallan(array &$challans, BigDecimal $qty, string $billDate): array
    {
        $parts = [];
        foreach ($challans as $n => [$date, $left]) {
            $take = $left->isLessThan($qty) ? $left : $qty;
            if (! $take->isPositive()) {
                continue;
            }
            $parts[] = [$date, $take];
            $challans[$n][1] = $left->minus($take);
            $qty = $qty->minus($take);
        }
        if ($qty->isPositive() || $parts === []) {
            $parts[] = [$billDate, $qty];
        }

        return $parts;
    }

    private function postBills(Voucher $v): void
    {
        $type = $v->voucher_type;
        $party = $v->party;

        if (in_array($type, [VoucherType::Sales, VoucherType::Purchase, VoucherType::GstExpense, VoucherType::AssetPurchase], true)) {
            // An expense paid from cash or bank leaves nothing to pay.
            if ($party === null || ! $party->maintain_bill_by_bill || ($type->hasLedgerLines() && $v->cash_bank_ledger_id !== null)) {
                return;
            }
            $side = $type === VoucherType::Sales ? DrCr::Dr : DrCr::Cr;
            $billNo = $type === VoucherType::Sales ? $v->voucher_number : ($v->reference_no ?? $v->voucher_number);
            $existing = BillReference::query()->where('voucher_id', $v->id)->where('ref_type', BillRefType::New->value)->first();
            $attrs = [
                'ledger_id' => $party->id, 'voucher_id' => $v->id, 'ref_type' => BillRefType::New->value,
                'bill_no' => $billNo, 'bill_date' => ($v->reference_date ?? $v->date)->toDateString(),
                'due_date' => $v->due_date?->toDateString(), 'amount' => Money::str($v->grand_total), 'dr_cr' => $side->value,
            ];
            if ($existing) {
                $adjusted = Money::of((string) BillReference::query()->where('against_id', $existing->id)->sum('amount'));
                if ($adjusted->isGreaterThan(Money::of($v->grand_total))) {
                    throw new DomainException('New total is less than the amount already received/paid against this bill.', 'BILL_HAS_ADJUSTMENTS');
                }
                $existing->fill($attrs)->save();
                // A changed bill number shows on the receipts and notes adjusted against it too (T-226).
                BillReference::query()->where('against_id', $existing->id)->update(['bill_no' => $billNo]);
            } else {
                BillReference::query()->create($attrs);
            }

            return;
        }

        if (in_array($type, [VoucherType::CreditNote, VoucherType::DebitNote], true)) {
            if ($party === null || ! $party->maintain_bill_by_bill) {
                return;
            }
            $side = $type === VoucherType::CreditNote ? DrCr::Cr : DrCr::Dr;
            $against = $v->original_voucher_id
                ? BillReference::query()->where('voucher_id', $v->original_voucher_id)->where('ref_type', BillRefType::New->value)->first()
                : null;
            $amount = Money::of($v->grand_total);
            if ($against !== null) {
                $pending = $this->outstanding($against);
                $adjust = $pending->isLessThan($amount) ? $pending : $amount;
                if ($adjust->isPositive()) {
                    $this->createRef($v, $party->id, BillRefType::Against, $adjust, $side, $against);
                }
                $amount = $amount->minus($adjust);
            }
            if ($amount->isPositive()) {
                $this->createRef($v, $party->id, BillRefType::OnAccount, $amount, $side, null);
            }

            return;
        }

        if (in_array($type, [VoucherType::Receipt, VoucherType::Payment, VoucherType::Journal], true)) {
            foreach ($v->items as $item) {
                if (empty($item->allocations)) {
                    continue;
                }
                $side = match ($type) {
                    VoucherType::Receipt => DrCr::Cr,
                    VoucherType::Payment => DrCr::Dr,
                    default => DrCr::from((string) $item->dr_cr),
                };
                $sum = BigDecimal::zero();
                foreach ($item->allocations as $alloc) {
                    $amount = Money::round2($alloc['amount'] ?? '0');
                    if (! $amount->isPositive()) {
                        continue;
                    }
                    $refType = BillRefType::from((string) $alloc['type']);
                    $against = null;
                    if ($refType === BillRefType::Against) {
                        $against = BillReference::query()->whereKey((int) ($alloc['bill_reference_id'] ?? 0))
                            ->where('ledger_id', $item->ledger_id)->where('ref_type', BillRefType::New->value)->first();
                        if ($against === null) {
                            throw new DomainException('Selected bill does not belong to this party.', 'VALIDATION_FAILED');
                        }
                        if ($amount->isGreaterThan($this->outstanding($against))) {
                            throw new DomainException("Amount for bill {$against->bill_no} is more than its pending amount.", 'ALLOCATION_EXCEEDS_BILL');
                        }
                    }
                    $this->createRef($v, (int) $item->ledger_id, $refType, $amount, $side, $against);
                    $sum = $sum->plus($amount);
                }
                if ($sum->isGreaterThan(Money::of($item->line_total))) {
                    throw new DomainException('Bill allocations are more than the line amount.', 'ALLOCATION_EXCEEDS_LINE');
                }
            }
        }
    }

    private function createRef(Voucher $v, int $ledgerId, BillRefType $type, BigDecimal $amount, DrCr $side, ?BillReference $against): void
    {
        BillReference::query()->create([
            'ledger_id' => $ledgerId,
            'voucher_id' => $v->id,
            'ref_type' => $type->value,
            'against_id' => $against?->id,
            'bill_no' => $against->bill_no ?? $v->voucher_number,
            'bill_date' => $v->date->toDateString(),
            'due_date' => null,
            'amount' => Money::str($amount),
            'dr_cr' => $side->value,
        ]);
    }

    public function outstanding(BillReference $bill): BigDecimal
    {
        $adjusted = Money::of((string) BillReference::query()->where('against_id', $bill->id)->sum('amount'));

        return Money::of($bill->amount)->minus($adjusted);
    }

    private function sys(SystemLedger $key): int
    {
        return $this->systemIds[app(CurrentCompany::class)->id().':'.$key->value] ??= (int) Ledger::query()->where('system_key', $key->value)->value('id');
    }
}
