<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\VoucherType;
use App\Support\Money;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class VoucherItem extends Model
{
    public $timestamps = false;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'qty' => 'decimal:3',
            'rate' => 'decimal:4',
            'discount_pct' => 'decimal:2',
            'discount_amount' => 'decimal:2',
            'taxable_amount' => 'decimal:2',
            'gst_rate' => 'decimal:2',
            'cgst_amount' => 'decimal:2',
            'sgst_amount' => 'decimal:2',
            'igst_amount' => 'decimal:2',
            'line_total' => 'decimal:2',
            'allocations' => 'array',
        ];
    }

    /** A charge after tax on a bill brought from Tally (freight, TDS, cess): a ledger and an amount, no product. */
    public function isOtherCharge(Voucher $voucher): bool
    {
        return $this->product_id === null && $this->ledger_id !== null
            && $voucher->voucher_type->hasItems() && ! $voucher->hasLedgerLines() && Money::of($this->taxable_amount)->isZero();
    }

    /** Loading, freight and the like on a purchase bill, before GST: booked to an expense ledger, no product (T-273). */
    public function isPurchaseCharge(Voucher $voucher): bool
    {
        return $this->product_id === null && $this->ledger_id !== null
            && $voucher->voucher_type === VoucherType::Purchase && ! Money::of($this->taxable_amount)->isZero();
    }

    /** @return BelongsTo<Voucher, $this> */
    public function voucher(): BelongsTo
    {
        return $this->belongsTo(Voucher::class);
    }

    /** @return BelongsTo<Product, $this> */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class)->withTrashed();
    }

    /** @return BelongsTo<Ledger, $this> */
    public function ledger(): BelongsTo
    {
        return $this->belongsTo(Ledger::class)->withTrashed();
    }

    /** @return BelongsTo<Unit, $this> */
    public function unit(): BelongsTo
    {
        return $this->belongsTo(Unit::class);
    }
}
