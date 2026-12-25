<?php

declare(strict_types=1);

namespace App\Actions\Masters;

use App\Domain\Accounting\Audit;
use App\Domain\Accounting\VoucherService;
use App\Domain\Exceptions\DomainException;
use App\Domain\Inventory\FifoStockService;
use App\Models\GstRate;
use App\Models\Product;
use App\Models\StockFifoLayer;
use App\Models\StockMovement;
use App\Support\Money;
use App\Support\Tenancy\CurrentCompany;
use Illuminate\Support\Facades\DB;

/** Product master (module 07). */
final class ProductActions
{
    public function __construct(private readonly FifoStockService $fifo, private readonly CurrentCompany $current) {}

    /**
     * @param  array<string, mixed>  $data
     * @param  bool  $anyRate  a GST rate that is not in the GST tax masters yet (3% on gold) is added there; only for items read from Tally
     */
    public function save(array $data, ?Product $product = null, bool $anyRate = false): Product
    {
        $product ??= new Product;
        $before = $product->exists ? Audit::snapshot($product) : null;
        if ($anyRate && isset($data['gst_rate'])) {
            GstRate::query()->firstOrCreate(['rate' => Money::str($data['gst_rate'])]);
        }
        if (! $anyRate && isset($data['gst_rate']) && ! VoucherService::isAllowedRate((string) $data['gst_rate'])) {
            throw new DomainException('GST rate is not allowed.', 'VALIDATION_FAILED', ['gst_rate' => ['Choose '.implode(', ', array_keys(GstRate::options())).', or add the rate in GST tax masters.']]);
        }
        if (! empty($data['hsn_sac']) && ! preg_match('/^\d{4}(\d{2}(\d{2})?)?$/', (string) $data['hsn_sac'])) {
            throw new DomainException('HSN/SAC must be 4, 6 or 8 digits.', 'VALIDATION_FAILED', ['hsn_sac' => ['HSN/SAC must be 4, 6 or 8 digits.']]);
        }
        if (Product::withTrashed()->where('name', $data['name'] ?? $product->name)->when($product->exists, fn ($q) => $q->whereKeyNot($product->id))->exists()) {
            throw new DomainException('A product with this name already exists.', 'VALIDATION_FAILED', ['name' => ['A product with this name already exists.']]);
        }

        // Empty optional numbers from the app/web arrive as null; these columns default to 0.
        foreach (['purchase_rate', 'sales_rate', 'opening_qty', 'opening_rate'] as $k) {
            if (array_key_exists($k, $data) && ($data[$k] === null || $data[$k] === '')) {
                $data[$k] = '0';
            }
        }
        if (array_key_exists('min_stock_alert', $data) && $data['min_stock_alert'] === '') {
            $data['min_stock_alert'] = null;
        }

        return DB::transaction(function () use ($data, $product, $before): Product {
            $openingChanged = ! $product->exists
                || (isset($data['opening_qty']) && (string) $data['opening_qty'] !== (string) $product->opening_qty)
                || (isset($data['opening_rate']) && (string) $data['opening_rate'] !== (string) $product->opening_rate)
                || (isset($data['type']) && $data['type'] !== $product->type);
            unset($data['company_id']);
            $product->fill(array_intersect_key($data, array_flip($product->getFillable())));
            $product->save();
            Audit::saved($product, $before);
            if ($openingChanged) {
                $this->fifo->syncOpening($product->refresh(), $this->current->require()->books_begin_date->toDateString());
                $this->fifo->rebuild($product, true);
            }

            return $product;
        });
    }

    public function delete(Product $product): void
    {
        if ($product->isUsed()) {
            throw new DomainException('Product is used in vouchers; deactivate it instead.', 'PRODUCT_IN_USE');
        }
        DB::transaction(function () use ($product): void {
            Audit::deleted($product);
            StockFifoLayer::query()->where('product_id', $product->id)->delete();
            StockMovement::query()->where('product_id', $product->id)->delete();
            $product->forceDelete();
        });
    }
}
