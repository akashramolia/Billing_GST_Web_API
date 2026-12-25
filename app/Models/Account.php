<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/** A SaaS subscriber (tenant). */
class Account extends Model
{
    public const STATUS_ACTIVE = 'active';

    public const STATUS_SUSPENDED = 'suspended';

    protected $fillable = ['name', 'email', 'mobile', 'status', 'plan_id', 'admin_id', 'tally_sync', 'gst_lookup', 'deletion_requested_at'];

    /** @var array<string, mixed> */
    protected $attributes = ['gst_lookup' => true];

    protected function casts(): array
    {
        return ['deletion_requested_at' => 'datetime', 'tally_sync' => 'boolean', 'gst_lookup' => 'boolean'];
    }

    /**
     * The login that owns the account. The people it added are members().
     *
     * @return HasMany<User, $this>
     */
    public function users(): HasMany
    {
        return $this->hasMany(User::class)->whereNull('removed_at');
    }

    /**
     * People the owner added (module 30).
     *
     * @return HasMany<AccountMember, $this>
     */
    public function members(): HasMany
    {
        return $this->hasMany(AccountMember::class);
    }

    /** Everyone who works in this account, with the owner. */
    public function userCount(): int
    {
        return $this->users()->count() + $this->members()->count();
    }

    /** Neither suspended nor waiting to be deleted. */
    public function isOpen(): bool
    {
        return ! $this->isSuspended() && $this->deletion_requested_at === null;
    }

    /** @return HasMany<AccountRole, $this> */
    public function roles(): HasMany
    {
        return $this->hasMany(AccountRole::class);
    }

    /** @return HasMany<Company, $this> */
    public function companies(): HasMany
    {
        return $this->hasMany(Company::class);
    }

    /** @return BelongsTo<Plan, $this> */
    public function plan(): BelongsTo
    {
        return $this->belongsTo(Plan::class);
    }

    /** @return HasOne<Subscription, $this> */
    public function subscription(): HasOne
    {
        return $this->hasOne(Subscription::class)->latestOfMany();
    }

    /**
     * Group admin that manages this subscriber (T-04A).
     *
     * @return BelongsTo<User, $this>
     */
    public function admin(): BelongsTo
    {
        return $this->belongsTo(User::class, 'admin_id');
    }

    /**
     * Subscribers the admin may see and manage: all for a super admin, own for a group admin, none otherwise.
     *
     * @param  Builder<Account>  $query
     */
    public function scopeManagedBy(Builder $query, ?User $admin): void
    {
        if ($admin === null || ! $admin->isAdmin()) {
            $query->whereRaw('1 = 0');
        } elseif ($admin->isGroupAdmin()) {
            $query->where('admin_id', $admin->id);
        }
    }

    public function isManagedBy(?User $admin): bool
    {
        return $admin !== null && ($admin->isSuperAdmin() || ($admin->isGroupAdmin() && $this->admin_id === $admin->id));
    }

    public function isSuspended(): bool
    {
        return $this->status === self::STATUS_SUSPENDED;
    }
}
