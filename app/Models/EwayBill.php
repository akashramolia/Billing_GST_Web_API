<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** The e-way bill of a voucher: transport details, then the number the portal gave (module 28). */
class EwayBill extends Model
{
    use BelongsToCompany;

    public const PENDING = 'pending';

    public const ACTIVE = 'active';

    public const CANCELLED = 'cancelled';

    public const STATUS = [self::PENDING => 'Number pending', self::ACTIVE => 'Active', self::CANCELLED => 'Cancelled'];

    public const MODES = [1 => 'Road', 2 => 'Rail', 3 => 'Air', 4 => 'Ship'];

    public const VEHICLE_TYPES = ['R' => 'Regular', 'O' => 'Over dimensional cargo'];

    /** Why a delivery challan moves goods. Bills, returns and purchases have a fixed code. */
    public const CHALLAN_TYPES = [4 => 'Job work', 5 => 'For own use', 10 => 'Line sales', 11 => 'Recipient not known', 12 => 'Exhibition or fair', 8 => 'Other'];

    public const SUB_TYPES = [1 => 'Supply', 7 => 'Sales return'] + self::CHALLAN_TYPES;

    /** The cancel reasons of both portals. */
    public const CANCEL_REASONS = [1 => 'Duplicate', 2 => 'Order cancelled', 3 => 'Data entry mistake', 4 => 'Other'];

    protected $guarded = ['id', 'company_id'];

    protected function casts(): array
    {
        return [
            'sub_type' => 'integer', 'transport_mode' => 'integer', 'distance_km' => 'integer', 'cancel_reason' => 'integer',
            'transport_doc_date' => 'date', 'generated_at' => 'datetime', 'valid_until' => 'datetime', 'cancelled_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Voucher, $this> */
    public function voucher(): BelongsTo
    {
        return $this->belongsTo(Voucher::class);
    }

    /** Both portals take a cancellation only within 24 hours. */
    public function canBeCancelledOnPortal(): bool
    {
        return $this->status === self::ACTIVE && $this->generated_at !== null && $this->generated_at->copy()->addDay()->isFuture();
    }
}
