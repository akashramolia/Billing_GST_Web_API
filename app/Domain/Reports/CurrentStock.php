<?php

declare(strict_types=1);

namespace App\Domain\Reports;

use App\Domain\Inventory\FifoStockService;
use App\Models\Product;
use App\Support\Money;

/** Current stock with FIFO value and low-stock flag (module 16). filters: to (as of), category_id, low_stock */
class CurrentStock extends Report
{
    public function __construct(private readonly FifoStockService $fifo) {}

    public function key(): string
    {
        return 'stock-current';
    }

    public function title(): string
    {
        return 'Current Stock';
    }

    public function columns(array $filters): array
    {
        return [
            ['key' => 'name', 'label' => 'Product', 'type' => 'text'],
            ['key' => 'category', 'label' => 'Category', 'type' => 'text'],
            ['key' => 'unit', 'label' => 'Unit', 'type' => 'text'],
            ['key' => 'qty', 'label' => 'Quantity', 'type' => 'qty'],
            ['key' => 'value', 'label' => 'Value (FIFO)', 'type' => 'money'],
            ['key' => 'min_stock_alert', 'label' => 'Min Alert', 'type' => 'qty'],
            ['key' => 'low_stock', 'label' => 'Low Stock', 'type' => 'text'],
        ];
    }

    protected function normalize(array $filters): array
    {
        $filters['to'] = $filters['to'] ?? $filters['as_of'] ?? now()->toDateString();
        $filters['from'] = null;

        return $filters;
    }

    protected function rows(array $f): array
    {
        $products = Product::query()->with(['category', 'unit'])->where('type', 'goods')
            ->when(! empty($f['category_id']), fn ($q) => $q->where('category_id', (int) $f['category_id']))
            ->orderBy('name')->get();
        $pos = $this->fifo->positionAsOf($f['to'], $products->pluck('id')->all());

        $rows = [];
        foreach ($products as $p) {
            $qty = $pos[$p->id]['qty'] ?? Money::zero();
            $low = $p->min_stock_alert !== null && $qty->isLessThanOrEqualTo(Money::of($p->min_stock_alert));
            if (! empty($f['low_stock']) && ! $low) {
                continue;
            }
            $rows[] = [
                'product_id' => $p->id,
                'name' => $p->name,
                'category' => $p->category?->name,
                'unit' => $p->unit?->code,
                'qty' => Money::str($qty, 3),
                'value' => self::money($pos[$p->id]['value'] ?? Money::zero()),
                'min_stock_alert' => $p->min_stock_alert,
                'low_stock' => $low ? 'Yes' : 'No',
            ];
        }

        return [$rows, self::totalsOf($rows, ['value'])];
    }
}
