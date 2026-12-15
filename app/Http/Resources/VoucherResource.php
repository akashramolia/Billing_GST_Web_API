<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\Voucher;
use App\Support\Money;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Voucher */
class VoucherResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'voucher_type' => $this->voucher_type->value,
            'voucher_number' => $this->voucher_number,
            'date' => $this->date->toDateString(),
            'status' => $this->status->value,
            'client_uuid' => $this->client_uuid,
            'series_id' => $this->series_id,
            'financial_year_id' => $this->financial_year_id,
            'party_ledger_id' => $this->party_ledger_id,
            'party_name' => $this->whenLoaded('party', fn () => $this->party?->name),
            'billing_name' => $this->billing_name,
            'billing_address' => $this->billing_address,
            'billing_gstin' => $this->billing_gstin,
            'billing_mobile' => $this->billing_mobile,
            'cash_bank_ledger_id' => $this->cash_bank_ledger_id,
            'main_ledger_id' => $this->main_ledger_id,
            'reference_no' => $this->reference_no,
            'reference_date' => $this->reference_date?->toDateString(),
            'place_of_supply_state_id' => $this->place_of_supply_state_id,
            'is_interstate' => $this->is_interstate,
            'reverse_charge' => $this->reverse_charge,
            'payment_terms' => $this->payment_terms,
            'credit_days' => $this->credit_days,
            'due_date' => $this->due_date?->toDateString(),
            'original_voucher_id' => $this->original_voucher_id,
            'note_type' => $this->note_type,
            'reason' => $this->reason,
            'payment_mode' => $this->payment_mode?->value,
            'cheque_no' => $this->cheque_no,
            'cheque_date' => $this->cheque_date?->toDateString(),
            'narration' => $this->narration,
            'template' => $this->template,
            'taxable_total' => $this->taxable_total,
            'cgst_total' => $this->cgst_total,
            'sgst_total' => $this->sgst_total,
            'igst_total' => $this->igst_total,
            'round_off' => $this->round_off,
            'grand_total' => $this->grand_total,
            'amount_in_words' => Money::inWords($this->grand_total),
            'cancelled_at' => $this->cancelled_at?->toIso8601String(),
            'cancel_reason' => $this->cancel_reason,
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
            'items' => $this->whenLoaded('items', fn () => $this->items->map(fn ($i) => [
                'id' => $i->id,
                'line_no' => $i->line_no,
                'product_id' => $i->product_id,
                'ledger_id' => $i->ledger_id,
                'description' => $i->description,
                'hsn_sac' => $i->hsn_sac,
                'qty' => $i->qty,
                'unit_id' => $i->unit_id,
                'rate' => $i->rate,
                'discount_pct' => $i->discount_pct,
                'discount_amount' => $i->discount_amount,
                'taxable_amount' => $i->taxable_amount,
                'gst_rate' => $i->gst_rate,
                'cgst_amount' => $i->cgst_amount,
                'sgst_amount' => $i->sgst_amount,
                'igst_amount' => $i->igst_amount,
                'line_total' => $i->line_total,
                'amount' => $i->line_total,
                'dr_cr' => $i->dr_cr,
                'narration' => $i->narration,
                'allocations' => $i->allocations ?? [],
            ])->all()),
        ];
    }
}
