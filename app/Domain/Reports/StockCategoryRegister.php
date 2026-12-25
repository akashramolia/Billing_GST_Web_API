<?php

declare(strict_types=1);

namespace App\Domain\Reports;

use App\Domain\Inventory\FifoStockService;
use App\Models\Product;
use App\Models\StockMovement;
use App\Support\Money;
use Carbon\CarbonImmutable;

/** Opening, in, out and closing stock of each product category, with FIFO values. filters: from, to, category_id */
class StockCategoryRegister extends Report
{
    public function __construct(private readonly FifoStockService $fifo) {}

    public function key(): string
    {
        return 'stock-category-register';
    }

    public function title(): string
    {
        return 'Stock Category Register';
    }

    public function columns(array $filters): array
    {
        return [
            ['key' => 'name', 'label' => 'Category', 'type' => 'text'],
            ['key' => 'products', 'label' => 'Products', 'type' => 'int'],
            ['key' => 'opening_qty', 'label' => 'Opening Qty', 'type' => 'qty'],
            ['key' => 'in_qty', 'label' => 'In', 'type' => 'qty'],
            ['key' => 'out_qty', 'label' => 'Out', 'type' => 'qty'],
            ['key' => 'qty', 'label' => 'Closing Qty', 'type' => 'qty'],
            ['key' => 'opening_value', 'label' => 'Opening Value', 'type' => 'money'],
            ['key' => 'value', 'label' => 'Closing Value (FIFO)', 'type' => 'money'],
        ];
    }

    protected function rows(array $f): array
    {
        $products = Product::withTrashed()->with('category')->where('type', 'goods')
            ->when(! empty($f['category_id']), fn ($q) => $q->where('category_id', (int) $f['category_id']))->get();
        $ids = $products->pluck('id')->all();
        $opening = $this->fifo->positionAsOf(CarbonImmutable::parse($f['from'])->subDay()->toDateString(), $ids);
        $closing = $this->fifo->positionAsOf($f['to'], $ids);
        $moved = StockMovement::query()->whereIn('product_id', $ids)->whereBetween('date', [$f['from'], $f['to']])
            ->groupBy('product_id')
            ->selectRaw("product_id, SUM(CASE WHEN direction='in' THEN qty ELSE 0 END) as q_in, SUM(CASE WHEN direction='out' THEN qty ELSE 0 END) as q_out")
            ->toBase()->get()->keyBy('product_id');

        $rows = [];
        foreach ($products->groupBy(fn (Product $p) => $p->category->name ?? 'Uncategorised')->sortKeys() as $name => $list) {
            // Deleted products are only worth a row while they still hold or moved stock.
            $list = $list->filter(fn (Product $p) => ! $p->trashed() || isset($closing[$p->id]));
            if ($list->isEmpty()) {
                continue;
            }
            $qty = fn (array $pos): string => Money::str(Money::sum($list->map(fn (Product $p) => $pos[$p->id]['qty'] ?? Money::zero())), 3);
            $value = fn (array $pos): string => self::money(Money::sum($list->map(fn (Product $p) => $pos[$p->id]['value'] ?? Money::zero())));
            $rows[] = [
                'name' => (string) $name,
                'category_id' => $list->first()->category_id,
                'products' => $list->count(),
                'opening_qty' => $qty($opening),
                'in_qty' => Money::str(Money::sum($list->map(fn (Product $p) => (string) ($moved[$p->id]->q_in ?? '0'))), 3),
                'out_qty' => Money::str(Money::sum($list->map(fn (Product $p) => (string) ($moved[$p->id]->q_out ?? '0'))), 3),
                'qty' => $qty($closing),
                'opening_value' => $value($opening),
                'value' => $value($closing),
            ];
        }
        $totals = self::totalsOf($rows, ['opening_value', 'value']) + self::totalsOf($rows, ['opening_qty', 'in_qty', 'out_qty', 'qty'], 3);
        $totals['products'] = array_sum(array_column($rows, 'products'));

        return [$rows, $totals];
    }
}
