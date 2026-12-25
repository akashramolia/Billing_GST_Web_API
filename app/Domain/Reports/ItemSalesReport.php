<?php

declare(strict_types=1);

namespace App\Domain\Reports;

use App\Models\VoucherItem;
use App\Support\Money;
use App\Support\Tenancy\CurrentCompany;
use Carbon\CarbonImmutable;

/**
 * Item-level sales analysis. mode: product | customer | salesman | category | month | hsn | total.
 * With $purchase the same analysis runs on purchases less debit notes.
 * Quantity is net of credit-note returns (returned shown separately).
 */
class ItemSalesReport extends Report
{
    public function __construct(private readonly string $mode = 'product', private readonly bool $purchase = false) {}

    public function key(): string
    {
        if ($this->purchase) {
            return $this->mode === 'customer' ? 'purchase-register-supplier' : 'purchase-register-product';
        }

        return match ($this->mode) {
            'customer' => 'sales-register-customer',
            'salesman' => 'sales-register-salesman',
            'category' => 'quantity-category',
            'month' => 'quantity-monthly',
            'hsn' => 'hsn-summary',
            'total' => 'quantity-total',
            'product_qty' => 'quantity-product',
            default => 'sales-register-product',
        };
    }

    public function title(): string
    {
        if ($this->purchase) {
            return $this->mode === 'customer' ? 'Supplier-wise Purchase Report' : 'Product-wise Purchase Register';
        }

        return match ($this->mode) {
            'customer' => 'Customer-wise Sales Register',
            'salesman' => 'Salesman-wise Sales Report',
            'category' => 'Category-wise Quantity Sold',
            'month' => 'Monthly Quantity Sold',
            'hsn' => 'HSN Summary',
            'total' => 'Total Quantity Sold',
            'product_qty' => 'Product-wise Quantity Sold',
            default => 'Product-wise Sales Register',
        };
    }

    public function columns(array $filters): array
    {
        $label = match ($this->mode) {
            'customer' => $this->purchase ? 'Supplier' : 'Customer', 'salesman' => 'Salesman', 'category' => 'Category', 'month' => 'Month', 'hsn' => 'HSN/SAC', 'total' => 'Unit', default => 'Product',
        };
        $cols = [['key' => 'name', 'label' => $label, 'type' => 'text']];
        if ($this->mode === 'product' || $this->mode === 'product_qty') {
            $cols[] = ['key' => 'hsn_sac', 'label' => 'HSN', 'type' => 'text'];
        }
        if ($this->mode === 'hsn') {
            $cols[] = ['key' => 'uqc', 'label' => 'UQC', 'type' => 'text'];
        }
        $cols[] = ['key' => 'qty_sold', 'label' => $this->purchase ? 'Qty Bought' : 'Qty Sold', 'type' => 'qty'];
        $cols[] = ['key' => 'qty_returned', 'label' => 'Returned', 'type' => 'qty'];
        $cols[] = ['key' => 'qty', 'label' => 'Net Qty', 'type' => 'qty'];
        if (! in_array($this->mode, ['product_qty', 'total', 'month', 'category'], true)) {
            foreach (['taxable' => 'Taxable', 'cgst' => 'CGST', 'sgst' => 'SGST', 'igst' => 'IGST', 'total' => 'Total'] as $k => $l) {
                $cols[] = ['key' => $k, 'label' => $l, 'type' => 'money'];
            }
        } else {
            $cols[] = ['key' => 'taxable', 'label' => 'Value', 'type' => 'money'];
        }

        return $cols;
    }

    protected function rows(array $f): array
    {
        $group = match ($this->mode) {
            'customer' => ["COALESCE(ledgers.name, 'Cash')"],
            'salesman' => ["COALESCE(salesmen.name, 'No salesman')"],
            'category' => ["COALESCE(product_categories.name, 'Uncategorised')"],
            'month' => ["DATE_FORMAT(vouchers.date, '%Y-%m')"],
            'hsn' => ["COALESCE(voucher_items.hsn_sac, '')", "COALESCE(units.uqc, 'OTH')"],
            'total' => ["COALESCE(units.code, '-')"],
            default => ['COALESCE(products.name, voucher_items.description)', "COALESCE(voucher_items.hsn_sac, '')"],
        };
        [$main, $note] = $this->purchase ? ['purchase', 'debit_note'] : ['sales', 'credit_note'];
        $select = implode(', ', array_map(fn ($g, $i) => "{$g} as g{$i}", $group, array_keys($group)));

        $rows = VoucherItem::query()
            ->join('vouchers', 'vouchers.id', '=', 'voucher_items.voucher_id')
            ->leftJoin('products', 'products.id', '=', 'voucher_items.product_id')
            ->leftJoin('product_categories', 'product_categories.id', '=', 'products.category_id')
            ->leftJoin('units', 'units.id', '=', 'voucher_items.unit_id')
            ->leftJoin('ledgers', 'ledgers.id', '=', 'vouchers.party_ledger_id')
            ->leftJoin('salesmen', 'salesmen.id', '=', 'vouchers.salesman_id')
            ->where('vouchers.company_id', app(CurrentCompany::class)->id())
            ->where('vouchers.status', 'posted')
            ->whereIn('vouchers.voucher_type', [$main, $note])
            ->whereBetween('vouchers.date', [$f['from'], $f['to']])
            ->when(! empty($f['product_id']), fn ($q) => $q->where('voucher_items.product_id', (int) $f['product_id']))
            ->when(! empty($f['category_id']), fn ($q) => $q->where('products.category_id', (int) $f['category_id']))
            ->when(! empty($f['party_id']), fn ($q) => $q->where('vouchers.party_ledger_id', (int) $f['party_id']))
            ->when(! empty($f['salesman_id']), fn ($q) => $q->where('vouchers.salesman_id', (int) $f['salesman_id']))
            ->groupByRaw(implode(', ', $group))
            ->orderByRaw($group[0])
            ->selectRaw("{$select}, MIN(vouchers.party_ledger_id) as lid,
                SUM(CASE WHEN vouchers.voucher_type='{$main}' THEN voucher_items.qty ELSE 0 END) as qs,
                SUM(CASE WHEN vouchers.voucher_type='{$note}' THEN voucher_items.qty ELSE 0 END) as qr,
                SUM(CASE WHEN vouchers.voucher_type='{$main}' THEN taxable_amount ELSE -taxable_amount END) as t,
                SUM(CASE WHEN vouchers.voucher_type='{$main}' THEN cgst_amount ELSE -cgst_amount END) as c,
                SUM(CASE WHEN vouchers.voucher_type='{$main}' THEN sgst_amount ELSE -sgst_amount END) as s,
                SUM(CASE WHEN vouchers.voucher_type='{$main}' THEN igst_amount ELSE -igst_amount END) as i,
                SUM(CASE WHEN vouchers.voucher_type='{$main}' THEN line_total ELSE -line_total END) as v")
            ->toBase()->get()
            ->map(function ($r) {
                $name = (string) $r->g0;
                if ($this->mode === 'month') {
                    $name = CarbonImmutable::parse($name.'-01')->format('M Y');
                }

                return [
                    'name' => $name,
                    // Customer rows open that customer's ledger (web and app drill-down).
                    'ledger_id' => $this->mode === 'customer' && $r->lid !== null ? (int) $r->lid : null,
                    'hsn_sac' => $this->mode === 'product' || $this->mode === 'product_qty' ? (string) ($r->g1 ?? '') : ($this->mode === 'hsn' ? (string) $r->g0 : null),
                    'uqc' => $this->mode === 'hsn' ? (string) $r->g1 : null,
                    'qty_sold' => Money::str((string) $r->qs, 3),
                    'qty_returned' => Money::str((string) $r->qr, 3),
                    'qty' => Money::str(Money::of((string) $r->qs)->minus(Money::of((string) $r->qr)), 3),
                    'taxable' => self::money((string) $r->t),
                    'cgst' => self::money((string) $r->c),
                    'sgst' => self::money((string) $r->s),
                    'igst' => self::money((string) $r->i),
                    'total' => self::money((string) $r->v),
                ];
            })->all();

        $totals = self::totalsOf($rows, ['taxable', 'cgst', 'sgst', 'igst', 'total']);
        foreach (['qty_sold', 'qty_returned', 'qty'] as $k) {
            $totals[$k] = Money::str(Money::sum(array_column($rows, $k)), 3);
        }

        return [$rows, $totals];
    }
}
