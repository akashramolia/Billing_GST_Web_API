<?php

declare(strict_types=1);

namespace App\Domain\Reports;

use App\Models\Voucher;
use App\Support\Money;
use Carbon\CarbonImmutable;

/** Client spec §7B: per month invoices, qty, taxable, CGST, SGST, IGST, total GST, invoice amount. */
class MonthlySalesSummary extends Report
{
    public function __construct(private readonly bool $purchase = false) {}

    public function key(): string
    {
        return $this->purchase ? 'purchase-summary-monthly' : 'sales-summary-monthly';
    }

    public function title(): string
    {
        return $this->purchase ? 'Monthly Purchase Report' : 'Monthly Sales Summary';
    }

    public function columns(array $filters): array
    {
        return [
            ['key' => 'month', 'label' => 'Month', 'type' => 'text'],
            ['key' => 'invoices', 'label' => $this->purchase ? 'Bills' : 'Invoices', 'type' => 'int'],
            ['key' => 'qty', 'label' => 'Quantity', 'type' => 'qty'],
            ['key' => 'taxable', 'label' => $this->purchase ? 'Taxable Purchase' : 'Taxable Sales', 'type' => 'money'],
            ['key' => 'cgst', 'label' => 'CGST', 'type' => 'money'],
            ['key' => 'sgst', 'label' => 'SGST', 'type' => 'money'],
            ['key' => 'igst', 'label' => 'IGST', 'type' => 'money'],
            ['key' => 'total_gst', 'label' => 'Total GST', 'type' => 'money'],
            ['key' => 'amount', 'label' => $this->purchase ? 'Bill Amount' : 'Invoice Amount', 'type' => 'money'],
        ];
    }

    protected function rows(array $f): array
    {
        $base = Voucher::query()->where('vouchers.voucher_type', $this->purchase ? 'purchase' : 'sales')->where('vouchers.status', 'posted')->whereBetween('vouchers.date', [$f['from'], $f['to']]);
        $money = (clone $base)->groupByRaw("DATE_FORMAT(date, '%Y-%m')")
            ->selectRaw("DATE_FORMAT(date, '%Y-%m') as m, COUNT(*) as cnt, SUM(taxable_total) as t, SUM(cgst_total) as c, SUM(sgst_total) as s, SUM(igst_total) as i, SUM(grand_total) as g")
            ->toBase()->get()->keyBy('m');
        $qty = (clone $base)->join('voucher_items', 'voucher_items.voucher_id', '=', 'vouchers.id')
            ->groupByRaw("DATE_FORMAT(vouchers.date, '%Y-%m')")->selectRaw("DATE_FORMAT(vouchers.date, '%Y-%m') as m, SUM(voucher_items.qty) as q")
            ->toBase()->pluck('q', 'm');

        $rows = [];
        foreach ($money as $m => $r) {
            $rows[] = [
                'month' => CarbonImmutable::parse($m.'-01')->format('M Y'),
                'period' => $m,
                'invoices' => (int) $r->cnt,
                'qty' => Money::str((string) ($qty[$m] ?? '0'), 3),
                'taxable' => self::money((string) $r->t),
                'cgst' => self::money((string) $r->c),
                'sgst' => self::money((string) $r->s),
                'igst' => self::money((string) $r->i),
                'total_gst' => self::money(Money::of((string) $r->c)->plus(Money::of((string) $r->s))->plus(Money::of((string) $r->i))),
                'amount' => self::money((string) $r->g),
            ];
        }
        usort($rows, fn ($a, $b) => strcmp($a['period'], $b['period']));
        $totals = self::totalsOf($rows, ['taxable', 'cgst', 'sgst', 'igst', 'total_gst', 'amount']);
        $totals['invoices'] = array_sum(array_column($rows, 'invoices'));
        $totals['qty'] = Money::str(Money::sum(array_column($rows, 'qty')), 3);

        return [$rows, $totals];
    }
}
