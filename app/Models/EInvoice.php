<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** The invoice reference number (IRN) and signed QR code the e-invoice portal gave for a bill or credit note (module 28). */
class EInvoice extends Model
{
    use BelongsToCompany;

    public const ACTIVE = 'active';

    public const CANCELLED = 'cancelled';

    public const STATUS = [self::ACTIVE => 'Active', self::CANCELLED => 'Cancelled'];

    protected $table = 'e_invoices';

    protected $guarded = ['id', 'company_id'];

    protected function casts(): array
    {
        return ['ack_at' => 'datetime', 'cancelled_at' => 'datetime', 'cancel_reason' => 'integer'];
    }

    /** @return BelongsTo<Voucher, $this> */
    public function voucher(): BelongsTo
    {
        return $this->belongsTo(Voucher::class);
    }
}
