<?php

declare(strict_types=1);

namespace App\Domain\Reports;

use App\Models\Product;
use App\Models\StockMovement;
use App\Support\Money;

/** Product-wise in/out/balance by date (module 16). filters: product_id (required for detail), from, to */
class StockRegister extends Report
{
    public function key(): string
    {
        return 'stock-register';
    }

    public function title(): string
    {
        return 'Stock Register';
    }

    public function columns(array $filters): array
    {
        return [
            ['key' => 'date', 'label' => 'Date', 'type' => 'date'],
            ['key' => 'product', 'label' => 'Product', 'type' => 'text'],
            ['key' => 'particulars', 'label' => 'Particulars', 'type' => 'text'],
            ['key' => 'voucher_number', 'label' => 'Voucher No', 'type' => 'text'],
            ['key' => 'in_qty', 'label' => 'In', 'type' => 'qty'],
            ['key' => 'out_qty', 'label' => 'Out', 'type' => 'qty'],
            ['key' => 'balance', 'label' => 'Balance', 'type' => 'qty'],
            ['key' => 'value', 'label' => 'Value', 'type' => 'money'],
        ];
    }

    /** @return array{0: list<array<string, mixed>>, 1: array<string, mixed>} */
    public function forProduct(Product $product, ?string $from, ?string $to): array
    {
        return $this->run(['product_id' => $product->id, 'from' => $from, 'to' => $to]);
    }

    protected function rows(array $f): array
    {
        $productIds = ! empty($f['product_id']) ? [(int) $f['product_id']] : Product::query()->where('type', 'goods')->orderBy('name')->pluck('id')->all();
        $products = Product::withTrashed()->whereIn('id', $productIds)->get()->keyBy('id');
        $rows = [];
        $tIn = Money::zero();
        $tOut = Money::zero();

        foreach ($productIds as $pid) {
            $opening = StockMovement::query()->where('product_id', $pid)->where('date', '<', $f['from'])
                ->selectRaw("SUM(CASE WHEN direction='in' THEN qty ELSE -qty END) as q")->value('q');
            $balance = Money::of((string) ($opening ?? '0'));
            $rows[] = ['date' => $f['from'], 'product' => $products[$pid]->name ?? '', 'particulars' => 'Opening Balance', 'voucher_number' => null,
                'in_qty' => null, 'out_qty' => null, 'balance' => Money::str($balance, 3), 'value' => null, 'product_id' => $pid];

            $moves = StockMovement::query()->with('voucher')->where('product_id', $pid)->whereBetween('date', [$f['from'], $f['to']])
                ->orderBy('date')->orderByRaw("CASE WHEN direction='in' THEN 0 ELSE 1 END")->orderBy('id')->get();
            foreach ($moves as $m) {
                $qty = Money::of($m->qty);
                $balance = $m->direction === 'in' ? $balance->plus($qty) : $balance->minus($qty);
                $m->direction === 'in' ? $tIn = $tIn->plus($qty) : $tOut = $tOut->plus($qty);
                $rows[] = [
                    'date' => $m->date->toDateString(),
                    'product' => $products[$pid]->name ?? '',
                    'particulars' => $m->source === 'opening' ? 'Opening Stock' : ($m->voucher?->voucher_type->label().' — '.($m->voucher?->billing_name ?? '')),
                    'voucher_number' => $m->voucher?->voucher_number,
                    'voucher_id' => $m->voucher_id,
                    'in_qty' => $m->direction === 'in' ? Money::str($qty, 3) : null,
                    'out_qty' => $m->direction === 'out' ? Money::str($qty, 3) : null,
                    'balance' => Money::str($balance, 3),
                    'value' => $m->value,
                    'product_id' => $pid,
                ];
            }
        }

        return [$rows, ['in_qty' => Money::str($tIn, 3), 'out_qty' => Money::str($tOut, 3)]];
    }
}
