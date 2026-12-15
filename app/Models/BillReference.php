<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\BillRefType;
use App\Enums\DrCr;
use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class BillReference extends Model
{
    use BelongsToCompany;

    public $timestamps = false;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['ref_type' => BillRefType::class, 'dr_cr' => DrCr::class, 'bill_date' => 'date', 'due_date' => 'date', 'amount' => 'decimal:2'];
    }

    /** @return HasMany<BillReference, $this> */
    public function adjustments(): HasMany
    {
        return $this->hasMany(BillReference::class, 'against_id');
    }

    /** @return BelongsTo<Voucher, $this> */
    public function voucher(): BelongsTo
    {
        return $this->belongsTo(Voucher::class);
    }

    /** @return BelongsTo<Ledger, $this> */
    public function ledger(): BelongsTo
    {
        return $this->belongsTo(Ledger::class)->withTrashed();
    }
}
