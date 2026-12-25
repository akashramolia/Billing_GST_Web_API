<?php

declare(strict_types=1);

namespace App\Domain\Inventory;

use App\Domain\Exceptions\DomainException;
use App\Models\Product;
use App\Models\StockFifoLayer;
use App\Models\StockMovement;
use App\Support\Money;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * FIFO stock valuation (docs/modules/08-inventory-fifo.md).
 * Movements are the source of truth; layers + outward values are rebuilt per product
 * whenever a movement of that product is added, changed or removed.
 */
final class FifoStockService
{
    /** @var array<int, Product>|null products to rebuild at the end of a batch; null outside a batch */
    private ?array $batch = null;

    /**
     * Saves many vouchers and rebuilds each product once at the end instead of after every voucher
     * (first sync with Tally: thousands of bills of the same few products).
     *
     * @template T
     *
     * @param  callable(): T  $work
     * @return T
     */
    public function inBatch(callable $work): mixed
    {
        if ($this->batch !== null) {
            return $work();
        }
        $this->batch = [];
        try {
            return $work();
        } finally {
            $this->endBatch();
        }
    }

    private function endBatch(): void
    {
        $products = $this->batch ?? [];
        $this->batch = null;
        foreach ($products as $product) {
            $this->rebuild($product, true);
        }
    }

    /** Replace the product's opening-stock movement from its master fields. */
    public function syncOpening(Product $product, string $booksBeginDate): void
    {
        StockMovement::query()->where('product_id', $product->id)->where('source', 'opening')->delete();

        $qty = Money::of($product->opening_qty);
        if ($product->isGoods() && $qty->isPositive()) {
            $rate = Money::of($product->opening_rate);
            StockMovement::query()->create([
                'company_id' => $product->company_id,
                'product_id' => $product->id,
                'voucher_id' => null,
                // Dated the day before books begin so it is "opening stock" for the first FY.
                'date' => CarbonImmutable::parse($booksBeginDate)->subDay()->toDateString(),
                'direction' => 'in',
                'qty' => (string) $qty,
                'rate' => (string) $rate,
                'value' => Money::str($qty->multipliedBy($rate)),
                'source' => 'opening',
            ]);
        }

        $this->rebuild($product, true);
    }

    /**
     * Rebuild layers and outward values of one product. Throws INSUFFICIENT_STOCK when
     * stock would go below zero at any point and negative stock is not allowed (D3).
     */
    public function rebuild(Product $product, bool $allowNegative): void
    {
        if ($this->batch !== null && $allowNegative) {
            $this->batch[$product->id] = $product;

            return;
        }
        $movements = StockMovement::query()
            ->where('product_id', $product->id)
            ->orderBy('date')
            ->orderByRaw("CASE WHEN direction = 'in' THEN 0 ELSE 1 END")
            ->orderBy('id')
            ->get();

        StockFifoLayer::query()->where('product_id', $product->id)->delete();

        $result = $this->simulate($movements, $allowNegative, $product->name);

        foreach ($result['out_values'] as $id => [$rate, $value]) {
            StockMovement::query()->whereKey($id)->update(['rate' => (string) $rate, 'value' => Money::str($value)]);
        }
        foreach ($result['in_rates'] as $id => [$rate, $value]) {
            StockMovement::query()->whereKey($id)->update(['rate' => (string) $rate, 'value' => Money::str($value)]);
        }

        $rows = [];
        foreach ($result['layers'] as $layer) {
            if ($layer['remaining']->isPositive()) {
                $rows[] = [
                    'company_id' => $product->company_id,
                    'product_id' => $product->id,
                    'in_movement_id' => $layer['movement_id'],
                    'date' => $layer['date'],
                    'qty_in' => (string) $layer['qty'],
                    'qty_remaining' => (string) $layer['remaining'],
                    'rate' => (string) $layer['rate'],
                ];
            }
        }
        if ($rows !== []) {
            StockFifoLayer::query()->insert($rows);
        }
    }

    /**
     * @param  Collection<int, StockMovement>  $movements  ordered
     * @return array{layers: list<array{movement_id: int, date: string, qty: BigDecimal, remaining: BigDecimal, rate: BigDecimal}>, out_values: array<int, array{0: BigDecimal, 1: BigDecimal}>, in_rates: array<int, array{0: BigDecimal, 1: BigDecimal}>, qty: BigDecimal}
     */
    public function simulate(Collection $movements, bool $allowNegative = true, string $productName = ''): array
    {
        $layers = [];
        $outValues = [];
        $inRates = [];
        $qtyOnHand = BigDecimal::zero();
        $lastRate = BigDecimal::zero();

        foreach ($movements as $m) {
            $qty = Money::of($m->qty);
            if ($m->direction === 'in') {
                $rate = Money::of($m->rate);
                // Returns (credit notes) and stock vouchers without a cost come in at the last known cost.
                if (in_array($m->source, ['credit_note', 'stock_journal'], true) && $rate->isZero()) {
                    $rate = $lastRate;
                    $inRates[$m->id] = [Money::round4($rate), Money::round2($qty->multipliedBy($rate))];
                }
                $layers[] = ['movement_id' => $m->id, 'date' => $m->date->toDateString(), 'qty' => $qty, 'remaining' => $qty, 'rate' => $rate];
                $qtyOnHand = $qtyOnHand->plus($qty);
                if ($rate->isPositive()) {
                    $lastRate = $rate;
                }

                continue;
            }

            if (! $allowNegative && $qtyOnHand->isLessThan($qty)) {
                throw DomainException::insufficientStock($productName, (string) Money::round3($qtyOnHand));
            }

            $need = $qty;
            $value = BigDecimal::zero();
            foreach ($layers as $i => $layer) {
                if ($need->isZero()) {
                    break;
                }
                if (! $layer['remaining']->isPositive()) {
                    continue;
                }
                $take = $layer['remaining']->isLessThan($need) ? $layer['remaining'] : $need;
                $value = $value->plus($take->multipliedBy($layer['rate']));
                $layers[$i]['remaining'] = $layer['remaining']->minus($take);
                $need = $need->minus($take);
                $lastRate = $layer['rate'];
            }
            if ($need->isPositive()) {
                $value = $value->plus($need->multipliedBy($lastRate));
            }
            $qtyOnHand = $qtyOnHand->minus($qty);
            $rate = $qty->isZero() ? BigDecimal::zero() : $value->dividedBy($qty, 4, RoundingMode::HalfUp);
            $outValues[$m->id] = [$rate, Money::round2($value)];
        }

        return ['layers' => $layers, 'out_values' => $outValues, 'in_rates' => $inRates, 'qty' => $qtyOnHand];
    }

    /**
     * FIFO quantity and value per product as of a date (inclusive) for the current company.
     *
     * @param  list<int>|null  $productIds
     * @return array<int, array{qty: BigDecimal, value: BigDecimal}>
     */
    public function positionAsOf(string $date, ?array $productIds = null): array
    {
        $movements = StockMovement::query()
            ->where('date', '<=', $date)
            ->when($productIds !== null, fn ($q) => $q->whereIn('product_id', $productIds))
            ->orderBy('product_id')
            ->orderBy('date')
            ->orderByRaw("CASE WHEN direction = 'in' THEN 0 ELSE 1 END")
            ->orderBy('id')
            ->get()
            ->groupBy('product_id');

        $out = [];
        foreach ($movements as $productId => $list) {
            $sim = $this->simulate($list);
            $value = BigDecimal::zero();
            foreach ($sim['layers'] as $layer) {
                if ($layer['remaining']->isPositive()) {
                    $value = $value->plus($layer['remaining']->multipliedBy($layer['rate']));
                }
            }
            if ($sim['qty']->isNegative()) {
                $value = BigDecimal::zero();
            }
            $out[(int) $productId] = ['qty' => $sim['qty'], 'value' => Money::round2($value)];
        }

        return $out;
    }

    public function closingValue(string $date): BigDecimal
    {
        return Money::sum(array_map(fn ($p) => $p['value'], $this->positionAsOf($date)))->toScale(2);
    }

    public function qtyOnHand(Product $product, ?string $date = null): BigDecimal
    {
        $in = StockMovement::query()->where('product_id', $product->id)->where('direction', 'in')
            ->when($date, fn ($q) => $q->where('date', '<=', $date))->sum('qty');
        $out = StockMovement::query()->where('product_id', $product->id)->where('direction', 'out')
            ->when($date, fn ($q) => $q->where('date', '<=', $date))->sum('qty');

        return Money::of((string) $in)->minus(Money::of((string) $out));
    }
}
