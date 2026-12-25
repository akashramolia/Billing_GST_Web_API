<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Enums\VoucherType;
use App\Models\BillReference;
use App\Models\Voucher;
use App\Support\Money;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Voucher */
class VoucherResource extends JsonResource
{
    /** Relations the detail endpoints load so the app can show names, not just ids. */
    public const DETAIL_RELATIONS = [
        'items.product', 'items.ledger', 'items.unit', 'party.state', 'cashBankLedger', 'mainLedger',
        'placeOfSupply', 'originalVoucher', 'entries.ledger', 'tallyLink', 'salesman', 'billedIn', 'sources', 'eInvoice', 'ewayBill',
    ];

    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'voucher_type' => $this->voucher_type->value,
            'voucher_number' => $this->voucher_number,
            'date' => $this->date->toDateString(),
            'status' => $this->status->value,
            // T-227: in a locked month; it can't be edited, cancelled or deleted.
            'month_locked' => $this->isMonthLocked(),
            // Made in Tally while the Tally sync is on; it can't be edited, cancelled or deleted here (module 24).
            'managed_in_tally' => $this->whenLoaded('tallyLink', fn () => $this->isManagedInTally()),
            'client_uuid' => $this->client_uuid,
            'series_id' => $this->series_id,
            'financial_year_id' => $this->financial_year_id,
            'party_ledger_id' => $this->party_ledger_id,
            'party_name' => $this->whenLoaded('party', fn () => $this->party?->name),
            'party' => $this->whenLoaded('party', fn () => $this->party === null ? null : [
                'id' => $this->party->id,
                'name' => $this->party->name,
                'gstin' => $this->party->gstin,
                'mobile' => $this->party->mobile,
                'state_code' => $this->party->relationLoaded('state') ? $this->party->state?->gst_code : null,
            ]),
            'cash_bank_ledger' => $this->whenLoaded('cashBankLedger', fn () => $this->cashBankLedger === null ? null : ['id' => $this->cashBankLedger->id, 'name' => $this->cashBankLedger->name]),
            'main_ledger' => $this->whenLoaded('mainLedger', fn () => $this->mainLedger === null ? null : ['id' => $this->mainLedger->id, 'name' => $this->mainLedger->name]),
            'place_of_supply' => $this->whenLoaded('placeOfSupply', fn () => $this->placeOfSupply === null ? null : ['id' => $this->placeOfSupply->id, 'name' => $this->placeOfSupply->name, 'code' => $this->placeOfSupply->gst_code]),
            'original_voucher' => $this->whenLoaded('originalVoucher', fn () => $this->originalVoucher === null ? null : ['id' => $this->originalVoucher->id, 'voucher_number' => $this->originalVoucher->voucher_number, 'date' => $this->originalVoucher->date->toDateString()]),
            'salesman_id' => $this->salesman_id,
            'salesman' => $this->whenLoaded('salesman', fn () => $this->salesman === null ? null : ['id' => $this->salesman->id, 'name' => $this->salesman->name]),
            // The bill made from this challan or proforma, and the challans a bill was made from (module 26).
            'billed_in' => $this->whenLoaded('billedIn', fn () => $this->billedIn === null ? null : self::brief($this->billedIn)),
            'sources' => $this->whenLoaded('sources', fn () => $this->sources->map(self::brief(...))->all()),
            // Module 28: numbers of the GST portals.
            'e_invoice' => $this->whenLoaded('eInvoice', fn () => $this->eInvoice === null ? null : ['id' => $this->eInvoice->id, 'status' => $this->eInvoice->status, 'irn' => $this->eInvoice->irn, 'ack_no' => $this->eInvoice->ack_no]),
            'eway_bill' => $this->whenLoaded('ewayBill', fn () => $this->ewayBill === null ? null : ['id' => $this->ewayBill->id, 'status' => $this->ewayBill->status, 'number' => $this->ewayBill->number, 'valid_until' => $this->ewayBill->valid_until?->toIso8601String()]),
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
            'itc_eligible' => $this->itc_eligible,
            // "meesho" / "flipkart" on a monthly state-wise bill of marketplace sales (module 31).
            'sales_channel' => $this->sales_channel,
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
                'product_name' => $i->relationLoaded('product') ? $i->product?->name : null,
                'ledger_id' => $i->ledger_id,
                'ledger_name' => $i->relationLoaded('ledger') ? $i->ledger?->name : null,
                'unit_code' => $i->relationLoaded('unit') ? $i->unit?->code : null,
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
                // A charge after tax on a bill from Tally: a ledger and an amount, no product.
                'is_other_charge' => $i->isOtherCharge($this->resource),
                // Loading, freight and the like on a purchase bill: an expense ledger and an amount before GST, no product.
                'is_purchase_charge' => $i->isPurchaseCharge($this->resource),
                'amount' => $i->line_total,
                'dr_cr' => $i->dr_cr,
                // Stock voucher lines: in or out of stock.
                'direction' => $this->voucher_type === VoucherType::StockJournal ? ($i->dr_cr === 'dr' ? 'in' : 'out') : null,
                'narration' => $i->narration,
                'allocations' => $this->allocationsWithBillNo($i->allocations ?? []),
            ])->all()),
            // Posted Dr/Cr lines (what PostingEngine wrote), for the "Ledger postings" view.
            'entries' => $this->whenLoaded('entries', fn () => $this->entries->sortBy('line_no')->values()->map(fn ($e) => [
                'ledger_id' => $e->ledger_id,
                'ledger_name' => $e->relationLoaded('ledger') ? $e->ledger?->name : null,
                'debit' => $e->debit,
                'credit' => $e->credit,
            ])->all()),
        ];
    }

    /** @return array{id: int, voucher_type: string, voucher_number: string, date: string} */
    private static function brief(Voucher $v): array
    {
        return ['id' => $v->id, 'voucher_type' => $v->voucher_type->value, 'voucher_number' => $v->voucher_number, 'date' => $v->date->toDateString()];
    }

    /**
     * Adds the bill number to each "against" allocation so the receipt/payment view can say
     * "Against INV/26-27/0001" instead of an id.
     *
     * @param  array<int, array<string, mixed>>  $allocations
     * @return array<int, array<string, mixed>>
     */
    private function allocationsWithBillNo(array $allocations): array
    {
        $ids = array_values(array_filter(array_map(fn ($a) => $a['bill_reference_id'] ?? null, $allocations)));
        if ($ids === []) {
            return $allocations;
        }
        $bills = BillReference::query()->whereIn('id', $ids)->pluck('bill_no', 'id');

        return array_map(function ($a) use ($bills) {
            $id = $a['bill_reference_id'] ?? null;
            if ($id !== null) {
                $a['bill_no'] = $bills[$id] ?? $a['bill_no'] ?? null;
            }

            return $a;
        }, $allocations);
    }
}
