<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;

class Company extends Model
{
    use SoftDeletes;

    protected $attributes = ['gst_registration_type' => 'regular', 'is_active' => true];

    protected $fillable = [
        'name', 'address', 'city', 'state_id', 'pincode', 'gstin', 'pan', 'mobile', 'email',
        'logo_path', 'signature_path', 'invoice_qr_path', 'gst_registration_type', 'books_begin_date', 'settings', 'is_active',
    ];

    protected function casts(): array
    {
        return ['settings' => 'array', 'books_begin_date' => 'date', 'is_active' => 'boolean'];
    }

    protected static function booted(): void
    {
        static::creating(function (Company $company): void {
            if (empty($company->slug)) {
                $company->slug = Str::lower(Str::random(10));
            }
        });
    }

    public function getRouteKeyName(): string
    {
        return 'id';
    }

    /** @return BelongsTo<Account, $this> */
    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }

    /** @return BelongsTo<State, $this> */
    public function state(): BelongsTo
    {
        return $this->belongsTo(State::class);
    }

    /**
     * Users of the subscriber who may open this company; its owner is not among them.
     *
     * @return BelongsToMany<AccountMember, $this>
     */
    public function members(): BelongsToMany
    {
        return $this->belongsToMany(AccountMember::class);
    }

    /** @return HasMany<FinancialYear, $this> */
    public function financialYears(): HasMany
    {
        return $this->hasMany(FinancialYear::class);
    }

    /** Typed setting with default from config/billing.php. */
    public function setting(string $key): mixed
    {
        $settings = $this->settings ?? [];

        return array_key_exists($key, $settings) ? $settings[$key] : config('billing.default_settings.'.$key);
    }

    public function booksBeginDate(): string
    {
        return $this->books_begin_date->toDateString();
    }

    public function isGstRegistered(): bool
    {
        return $this->gst_registration_type !== 'unregistered';
    }

    /** @return HasMany<Ledger, $this> */
    public function ledgers(): HasMany
    {
        return $this->hasMany(Ledger::class);
    }

    /** @return HasMany<AccountGroup, $this> */
    public function accountGroups(): HasMany
    {
        return $this->hasMany(AccountGroup::class);
    }

    /** @return HasMany<Product, $this> */
    public function products(): HasMany
    {
        return $this->hasMany(Product::class);
    }

    /** @return HasMany<Voucher, $this> */
    public function vouchers(): HasMany
    {
        return $this->hasMany(Voucher::class);
    }

    /** @return HasMany<ProductCategory, $this> */
    public function productCategories(): HasMany
    {
        return $this->hasMany(ProductCategory::class);
    }

    /** @return HasMany<Unit, $this> */
    public function units(): HasMany
    {
        return $this->hasMany(Unit::class);
    }

    /** @return HasMany<VoucherSeries, $this> */
    public function voucherSeries(): HasMany
    {
        return $this->hasMany(VoucherSeries::class);
    }
}
