<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Http\Controllers\Api\V1\CompanyController;
use App\Models\Company;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Company */
class CompanyResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'address' => $this->address,
            'city' => $this->city,
            'state_id' => $this->state_id,
            'state_code' => $this->state?->gst_code,
            'state_name' => $this->state?->name,
            'pincode' => $this->pincode,
            'gstin' => $this->gstin,
            'pan' => $this->pan,
            'mobile' => $this->mobile,
            'email' => $this->email,
            'invoice_qr_url' => CompanyController::qrUrl($this->resource),
            'logo_url' => $this->logo_path ? route('api.company.logo', ['company' => $this->id, 'v' => md5((string) $this->logo_path)]) : null,
            'gst_registration_type' => $this->gst_registration_type,
            'books_begin_date' => $this->books_begin_date?->toDateString(),
            'is_active' => $this->is_active,
            'settings' => array_merge(config('billing.default_settings'), $this->settings ?? []),
        ];
    }
}
