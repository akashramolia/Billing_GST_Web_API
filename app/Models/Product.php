<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Brick\Math\BigDecimal;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * @property BigDecimal|null $current_stock Quantity on hand set by FIFO stock service for API output (not a column).
 */
class Product extends Model
{
    use BelongsToCompany;
    use SoftDeletes;

    public const TYPE_GOODS = 'goods';

    public const TYPE_SERVICE = 'service';

    protected $attributes = ['type' => 'goods', 'is_active' => true, 'gst_rate' => '0'];

    protected $fillable = [
        'category_id', 'unit_id', 'name', 'description', 'code', 'barcode', 'type', 'hsn_sac', 'gst_rate', 'purchase_rate', 'sales_rate',
        'rate_includes_tax', 'opening_qty', 'opening_rate', 'min_stock_alert', 'is_active',
    ];

    protected function casts(): array
    {
        return [
            'gst_rate' => 'decimal:2',
            'purchase_rate' => 'decimal:4',
            'sales_rate' => 'decimal:4',
            'opening_qty' => 'decimal:3',
            'opening_rate' => 'decimal:4',
            'min_stock_alert' => 'decimal:3',
            'rate_includes_tax' => 'boolean',
            'is_active' => 'boolean',
        ];
    }

    /** @return BelongsTo<ProductCategory, $this> */
    public function category(): BelongsTo
    {
        return $this->belongsTo(ProductCategory::class, 'category_id');
    }

    /** @return BelongsTo<Unit, $this> */
    public function unit(): BelongsTo
    {
        return $this->belongsTo(Unit::class);
    }

    /** @return HasMany<StockMovement, $this> */
    public function movements(): HasMany
    {
        return $this->hasMany(StockMovement::class);
    }

    /**
     * Goods at or below their low-stock alert today (same rule as the Current stock report and the app's Low stock filter).
     *
     * @param  Builder<Product>  $query
     */
    public function scopeLowStock(Builder $query): void
    {
        $query->where('type', self::TYPE_GOODS)->whereNotNull('min_stock_alert')
            ->whereRaw(
                "(select coalesce(sum(case when sm.direction = 'in' then sm.qty else -sm.qty end), 0) from stock_movements sm where sm.product_id = products.id and sm.date <= ?) <= products.min_stock_alert",
                [now()->toDateString()],
            );
    }

    public function isGoods(): bool
    {
        return $this->type !== self::TYPE_SERVICE;
    }

    public function isUsed(): bool
    {
        return VoucherItem::query()->where('product_id', $this->id)->exists();
    }
}
