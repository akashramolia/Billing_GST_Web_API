<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\DrCr;
use App\Enums\PartyType;
use App\Enums\SystemLedger;
use App\Models\Concerns\BelongsToCompany;
use App\Support\Money;
use Brick\Math\BigDecimal;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * @property BigDecimal|null $balance Closing balance set by LedgerBalances for API/list output (not a column).
 */
class Ledger extends Model
{
    use BelongsToCompany;
    use SoftDeletes;

    protected $attributes = ['opening_balance' => '0', 'opening_type' => 'dr', 'is_active' => true, 'is_system' => false];

    protected $fillable = [
        'group_id', 'name', 'code', 'opening_balance', 'opening_type', 'party_type', 'gst_applicable', 'gstin', 'pan',
        'address', 'city', 'state_id', 'pincode', 'mobile', 'email', 'whatsapp_opt_in', 'credit_limit', 'credit_days',
        'bank_name', 'bank_account_no', 'ifsc', 'maintain_bill_by_bill', 'is_active',
    ];

    protected function casts(): array
    {
        return [
            'opening_balance' => 'decimal:2',
            'credit_limit' => 'decimal:2',
            'opening_type' => DrCr::class,
            'party_type' => PartyType::class,
            'gst_applicable' => 'boolean',
            'whatsapp_opt_in' => 'boolean',
            'whatsapp_opt_in_at' => 'datetime',
            'maintain_bill_by_bill' => 'boolean',
            'is_system' => 'boolean',
            'is_active' => 'boolean',
        ];
    }

    protected static function booted(): void
    {
        // When the customer agreed to WhatsApp reminders (module 33).
        static::saving(function (Ledger $ledger): void {
            if ($ledger->isDirty('whatsapp_opt_in')) {
                $ledger->whatsapp_opt_in_at = $ledger->whatsapp_opt_in ? now() : null;
            }
        });
    }

    /** @return BelongsTo<AccountGroup, $this> */
    public function group(): BelongsTo
    {
        return $this->belongsTo(AccountGroup::class, 'group_id');
    }

    /** @return BelongsTo<State, $this> */
    public function state(): BelongsTo
    {
        return $this->belongsTo(State::class);
    }

    /** @return HasMany<LedgerEntry, $this> */
    public function entries(): HasMany
    {
        return $this->hasMany(LedgerEntry::class);
    }

    /** Vouchers billed to this client or supplier. @return HasMany<Voucher, $this> */
    public function partyVouchers(): HasMany
    {
        return $this->hasMany(Voucher::class, 'party_ledger_id');
    }

    /** @return HasMany<BillReference, $this> */
    public function billReferences(): HasMany
    {
        return $this->hasMany(BillReference::class);
    }

    public static function system(SystemLedger $key): self
    {
        return static::query()->where('system_key', $key->value)->firstOrFail();
    }

    public function isUsed(): bool
    {
        return LedgerEntry::query()->where('ledger_id', $this->id)->exists()
            || BillReference::query()->where('ledger_id', $this->id)->exists()
            || Voucher::query()->where('party_ledger_id', $this->id)->exists();
    }

    /** Signed opening: positive = Dr. */
    public function signedOpening(): BigDecimal
    {
        $amount = Money::of($this->opening_balance);

        return $this->opening_type === DrCr::Cr ? $amount->negated() : $amount;
    }
}
