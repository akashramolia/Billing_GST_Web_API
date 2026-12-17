<?php

declare(strict_types=1);

namespace App\Models;

use Database\Factories\UserFactory;
use Filament\Models\Contracts\FilamentUser;
use Filament\Models\Contracts\HasTenants;
use Filament\Panel;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Collection;
use Laravel\Sanctum\HasApiTokens;

class User extends Authenticatable implements FilamentUser, HasTenants, MustVerifyEmail
{
    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory, Notifiable;

    protected $fillable = ['account_id', 'name', 'email', 'mobile', 'password', 'theme'];

    protected $hidden = ['password', 'remember_token'];

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'last_login_at' => 'datetime',
            'password' => 'hashed',
            'is_platform_admin' => 'boolean',
            'is_active' => 'boolean',
        ];
    }

    public const ROLE_SUPER = 'super';

    public const ROLE_GROUP = 'group';

    /** Any active platform admin (super or group, T-04A). */
    public function isAdmin(): bool
    {
        return $this->is_platform_admin && $this->is_active !== false;
    }

    public function isSuperAdmin(): bool
    {
        return $this->isAdmin() && $this->admin_role !== self::ROLE_GROUP;
    }

    public function isGroupAdmin(): bool
    {
        return $this->isAdmin() && $this->admin_role === self::ROLE_GROUP;
    }

    /** 'super' | 'group' | null for the API user object. */
    public function adminRole(): ?string
    {
        return $this->is_platform_admin ? ($this->admin_role === self::ROLE_GROUP ? self::ROLE_GROUP : self::ROLE_SUPER) : null;
    }

    /** Subscribers created by / assigned to this group admin. @return HasMany<Account, $this> */
    public function managedAccounts(): HasMany
    {
        return $this->hasMany(Account::class, 'admin_id');
    }

    /** @return BelongsTo<Account, $this> */
    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }

    public function canAccessPanel(Panel $panel): bool
    {
        if ($panel->getId() === 'admin') {
            return $this->isAdmin();
        }

        return $this->account_id !== null && $this->account !== null && ! $this->account->isSuspended() && $this->account->deletion_requested_at === null;
    }

    public function getTenants(Panel $panel): Collection
    {
        return $this->companies()->get();
    }

    public function canAccessTenant(Model $tenant): bool
    {
        return $tenant instanceof Company && $this->account_id !== null && $tenant->account_id === $this->account_id;
    }

    /** Companies of the user's account. @return \Illuminate\Database\Eloquent\Relations\HasMany<Company, $this> */
    public function companies(): HasMany
    {
        return $this->hasMany(Company::class, 'account_id', 'account_id');
    }
}
