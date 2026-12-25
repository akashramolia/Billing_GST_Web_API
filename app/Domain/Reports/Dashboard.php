<?php

declare(strict_types=1);

namespace App\Domain\Reports;

use App\Domain\Accounting\LedgerBalances;
use App\Enums\VoucherType;
use App\Models\Ledger;
use App\Models\Product;
use App\Models\Voucher;
use App\Support\Money;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;

/** Module 18. Figures exclude cancelled vouchers; sales are net of credit notes. */
final class Dashboard
{
    public function __construct(private readonly CurrentStock $stock, private readonly LedgerBalances $balances) {}

    /** @return array<string, mixed> */
    public function build(string $fyFrom, string $fyTo): array
    {
        $today = CarbonImmutable::now()->toDateString();
        $monthStart = CarbonImmutable::now()->startOfMonth()->toDateString();
        $sum = fn (string|array $type, string $from, string $to, string $col = 'grand_total') => Money::of((string) Voucher::query()->posted()
            ->whereIn('voucher_type', (array) $type)->where('itc_eligible', true)->whereBetween('date', [$from, $to])->sum($col));
        $net = fn (string $from, string $to, string $col = 'grand_total') => $sum('sales', $from, $to, $col)->minus($sum('credit_note', $from, $to, $col));
        $tax = fn (string $from, string $to) => Money::sum(array_map(fn ($c) => $net($from, $to, $c), ['cgst_total', 'sgst_total', 'igst_total']))
            ->minus(Money::sum(array_map(fn ($c) => $sum(VoucherType::inputTaxValues(), $from, $to, $c)->minus($sum('debit_note', $from, $to, $c)), ['cgst_total', 'sgst_total', 'igst_total'])));

        [$lowRows] = $this->stock->run(['to' => $today, 'low_stock' => true]);

        $cashBank = Ledger::query()->whereHas('group', fn ($q) => $q->whereIn('system_key', ['cash_in_hand', 'bank_accounts']))->pluck('id')->all();
        $debtors = Ledger::query()->where('party_type', 'customer')->pluck('id')->all();
        $creditors = Ledger::query()->where('party_type', 'supplier')->pluck('id')->all();

        $tiles = [
            ['key' => 'today_sales', 'label' => "Today's Sales", 'value' => Money::str($net($today, $today))],
            ['key' => 'month_sales', 'label' => 'Monthly Sales', 'value' => Money::str($net($monthStart, $today))],
            ['key' => 'fy_sales', 'label' => 'Sales (FY)', 'value' => Money::str($net($fyFrom, $fyTo))],
            self::purchaseTile($sum('purchase', $fyFrom, $fyTo), $sum('debit_note', $fyFrom, $fyTo)),
            ['key' => 'total_gst', 'label' => 'Net GST Payable (FY)', 'value' => Money::str($tax($fyFrom, $fyTo))],
            ['key' => 'month_gst', 'label' => 'Net GST (this month)', 'value' => Money::str($tax($monthStart, $today))],
            ['key' => 'total_customers', 'label' => 'Total Customers', 'value' => (string) count($debtors)],
            ['key' => 'total_suppliers', 'label' => 'Total Suppliers', 'value' => (string) count($creditors)],
            ['key' => 'total_products', 'label' => 'Total Products', 'value' => (string) Product::query()->count()],
            ['key' => 'low_stock', 'label' => 'Low Stock Alerts', 'value' => (string) count($lowRows)],
            ['key' => 'receivables', 'label' => 'Receivables', 'value' => Money::str(Money::sum($this->balances->closing($today, $debtors)))],
            ['key' => 'payables', 'label' => 'Payables', 'value' => Money::str(Money::sum($this->balances->closing($today, $creditors))->negated())],
            ['key' => 'cash_bank', 'label' => 'Cash + Bank', 'value' => Money::str(Money::sum($this->balances->closing($today, $cashBank)))],
        ];

        $monthly = Voucher::query()->posted()->whereIn('voucher_type', ['sales', 'credit_note', 'purchase', 'debit_note'])->whereBetween('date', [$fyFrom, $fyTo])
            ->groupByRaw("DATE_FORMAT(date, '%Y-%m'), voucher_type")
            ->selectRaw("DATE_FORMAT(date, '%Y-%m') as m, voucher_type as t, SUM(taxable_total) as tx, SUM(cgst_total) as c, SUM(sgst_total) as s, SUM(igst_total) as i, SUM(grand_total) as g")
            ->toBase()->get();
        $months = [];
        for ($d = CarbonImmutable::parse($fyFrom)->startOfMonth(); $d->toDateString() <= $fyTo; $d = $d->addMonth()) {
            $months[$d->format('Y-m')] = ['month' => $d->format('M Y'), 'period' => $d->format('Y-m'), 'sales' => Money::zero(), 'purchase' => Money::zero(), 'cgst' => Money::zero(), 'sgst' => Money::zero(), 'igst' => Money::zero()];
        }
        foreach ($monthly as $r) {
            if (! isset($months[$r->m])) {
                continue;
            }
            $sign = in_array($r->t, ['credit_note', 'debit_note'], true) ? -1 : 1;
            $g = Money::of((string) $r->g);
            if (in_array($r->t, ['sales', 'credit_note'], true)) {
                $months[$r->m]['sales'] = $months[$r->m]['sales']->plus($sign < 0 ? $g->negated() : $g);
                foreach (['cgst' => 'c', 'sgst' => 's', 'igst' => 'i'] as $k => $col) {
                    $v = Money::of((string) $r->{$col});
                    $months[$r->m][$k] = $months[$r->m][$k]->plus($sign < 0 ? $v->negated() : $v);
                }
            } else {
                $months[$r->m]['purchase'] = $months[$r->m]['purchase']->plus($sign < 0 ? $g->negated() : $g);
            }
        }
        $str = fn (array $m) => array_map(fn ($v) => $v instanceof BigDecimal ? Money::str($v) : $v, $m);

        return [
            'tiles' => $tiles,
            'charts' => [
                'monthly_sales' => array_values(array_map(fn ($m) => $str(['month' => $m['month'], 'period' => $m['period'], 'sales' => $m['sales'], 'purchase' => $m['purchase']]), $months)),
                'monthly_gst' => array_values(array_map(fn ($m) => $str(['month' => $m['month'], 'period' => $m['period'], 'cgst' => $m['cgst'], 'sgst' => $m['sgst'], 'igst' => $m['igst']]), $months)),
            ],
            'low_stock' => array_slice($lowRows, 0, 10),
        ];
    }

    /**
     * Total purchase as the Purchase Register shows it (Akash 21 Dec: the tile used to subtract
     * debit notes and so didn't match the register). Debit notes and the net figure go in `sub`.
     *
     * @return array{key: string, label: string, value: string, sub?: string}
     */
    public static function purchaseTile(BigDecimal $purchases, BigDecimal $debitNotes): array
    {
        $tile = ['key' => 'total_purchase', 'label' => 'Total Purchase (FY)', 'value' => Money::str($purchases)];
        if (! $debitNotes->isZero()) {
            $tile['sub'] = 'Debit notes ₹ '.Money::format($debitNotes).' · net ₹ '.Money::format($purchases->minus($debitNotes));
        }

        return $tile;
    }
}
