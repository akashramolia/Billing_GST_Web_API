<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\Product;
use App\Support\Money;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Product */
class ProductResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'code' => $this->code,
            'barcode' => $this->barcode,
            'category_id' => $this->category_id,
            'category_name' => $this->whenLoaded('category', fn () => $this->category?->name),
            'type' => $this->type,
            'unit_id' => $this->unit_id,
            'unit_code' => $this->whenLoaded('unit', fn () => $this->unit?->code),
            'description' => $this->description,
            'hsn_sac' => $this->hsn_sac,
            'gst_rate' => $this->gst_rate,
            'purchase_rate' => $this->purchase_rate,
            'sales_rate' => $this->sales_rate,
            'rate_includes_tax' => $this->rate_includes_tax,
            'opening_qty' => $this->opening_qty,
            'opening_rate' => $this->opening_rate,
            'min_stock_alert' => $this->min_stock_alert,
            'current_stock' => $this->when(isset($this->resource->current_stock), fn () => Money::str($this->resource->current_stock, 3)),
            'is_low_stock' => $this->when(isset($this->resource->current_stock), fn () => $this->min_stock_alert !== null && Money::of($this->resource->current_stock)->isLessThanOrEqualTo(Money::of($this->min_stock_alert))),
            'is_active' => $this->is_active,
        ];
    }
}
