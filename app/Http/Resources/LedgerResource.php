<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\Ledger;
use App\Support\Money;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Ledger */
class LedgerResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'code' => $this->code,
            'group_id' => $this->group_id,
            'group_name' => $this->whenLoaded('group', fn () => $this->group?->name),
            'opening_balance' => $this->opening_balance,
            'opening_type' => $this->opening_type?->value,
            'party_type' => $this->party_type?->value,
            'is_system' => (bool) $this->is_system,
            'system_key' => $this->system_key,
            'gst_applicable' => $this->gst_applicable,
            'gstin' => $this->gstin,
            'pan' => $this->pan,
            'address' => $this->address,
            'city' => $this->city,
            'state_id' => $this->state_id,
            'state_code' => $this->whenLoaded('state', fn () => $this->state?->gst_code),
            'pincode' => $this->pincode,
            'mobile' => $this->mobile,
            'email' => $this->email,
            'whatsapp_opt_in' => (bool) $this->whatsapp_opt_in,
            'whatsapp_opt_in_at' => $this->whatsapp_opt_in_at?->toIso8601String(),
            'credit_limit' => $this->credit_limit,
            'credit_days' => $this->credit_days,
            'bank_name' => $this->bank_name,
            'bank_account_no' => $this->bank_account_no,
            'ifsc' => $this->ifsc,
            'maintain_bill_by_bill' => $this->maintain_bill_by_bill,
            'is_active' => $this->is_active,
            'balance' => $this->when(isset($this->resource->balance), fn () => Money::str($this->resource->balance)),
            'balance_type' => $this->when(isset($this->resource->balance), fn () => Money::of($this->resource->balance)->isNegative() ? 'Cr' : 'Dr'),
        ];
    }
}
