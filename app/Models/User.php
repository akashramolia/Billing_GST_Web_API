<?php

declare(strict_types=1);

namespace App\Models;

use App\Domain\Access\Permissions;
use App\Domain\Saas\SubscriberAdmin;
use App\Support\Tenancy\CurrentCompany;
use Database\Factories\UserFactory;
use Filament\Models\Contracts\FilamentUser;
use Filament\Models\Contracts\HasTenants;
use Filament\Panel;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Builder;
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
            'is_owner' => 'boolean',
            'removed_at' => 'datetime',
        ];
    }

    public const TURNED_OFF = 'Your login has been turned off.';

    public const NO_COMPANY = 'No company is assigned to you yet. Ask the owner of the business.';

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

    /**
     * Subscribers created by / assigned to this group admin.
     *
     * @return HasMany<Account, $this>
     */
    public function managedAccounts(): HasMany
    {
        return $this->hasMany(Account::class, 'admin_id');
    }

    /**
     * Plan of a group admin (module 32); their subscribers are on it as well.
     *
     * @return BelongsTo<Plan, $this>
     */
    public function adminPlan(): BelongsTo
    {
        return $this->belongsTo(Plan::class, 'admin_plan_id');
    }

    /** @return BelongsTo<Account, $this> */
    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }

    /**
     * Subscribers this person works for because their owner added them, with a role in each (module 30).
     *
     * @return HasMany<AccountMember, $this>
     */
    public function memberships(): HasMany
    {
        return $this->hasMany(AccountMember::class);
    }

    /** The login itself: not turned off (admins) and not removed. */
    public function isActiveLogin(): bool
    {
        return $this->is_active !== false && $this->removed_at === null;
    }

    /** Owns a subscriber account, whatever company is open now. */
    public function hasOwnAccount(): bool
    {
        return $this->is_owner === true && $this->account_id !== null;
    }

    /**
     * The subscriber this request is about: that of the open company; without one the person's own account,
     * else the first they work for. Admins of the platform have none.
     */
    public function contextAccount(): ?Account
    {
        if ($this->is_platform_admin && $this->account_id === null) {
            return null;
        }
        $company = app(CurrentCompany::class)->get();
        if ($company !== null && $company->account_id !== $this->account_id) {
            return $company->account;
        }

        return $this->account ?? $this->activeMemberships()->first()?->account;
    }

    /** Owner of the subscriber this request is about. */
    public function isOwner(): bool
    {
        return $this->hasOwnAccount() && $this->contextAccount()?->id === $this->account_id;
    }

    /** Role in the subscriber this request is about; null for its owner. */
    public function contextRole(): ?AccountRole
    {
        return $this->isOwner() ? null : $this->activeMemberships()->firstWhere('account_id', $this->contextAccount()?->id)?->role;
    }

    /** @return Collection<int, AccountMember> */
    public function activeMemberships(): Collection
    {
        // An admin logged in as an owner sees only the subscriber they manage, not where else the owner works.
        if ($this->isImpersonated()) {
            return collect();
        }

        return $this->loadMissing(['memberships.role', 'memberships.account'])->memberships
            ->filter(fn (AccountMember $m): bool => $m->is_active && $m->account !== null && $m->account->isOpen())->values()->toBase();
    }

    private function isImpersonated(): bool
    {
        return auth()->id() === $this->id && SubscriberAdmin::currentImpersonator() !== null;
    }

    /**
     * May this user do it inside their own account? See Permissions for the names.
     *
     * @param  string  $permission  "area.action", a Permissions constant, or several joined with "|" of which one is enough
     */
    public function allows(string $permission): bool
    {
        if (! $this->isActiveLogin()) {
            return false;
        }
        if ($this->isOwner()) {
            return true;
        }
        $role = $this->contextRole();
        if ($role === null) {
            return false;
        }
        foreach (explode('|', $permission) as $one) {
            if ($one === Permissions::ANY) {
                return true;
            }
            foreach ($one === Permissions::LOOKUP ? Permissions::lookups() : [$one] as $p) {
                [$area, $action] = explode('.', $p) + [1 => ''];
                if ($role->allows($area, $action)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * What the user may do, for the app: area => actions.
     *
     * @return array<string, list<string>>
     */
    public function permissions(): array
    {
        return match (true) {
            ! $this->isActiveLogin() => [],
            $this->isOwner() => Permissions::everything(),
            default => Permissions::clean($this->contextRole()->permissions ?? []),
        };
    }

    public function canAccessPanel(Panel $panel): bool
    {
        if ($panel->getId() === 'admin') {
            return $this->isAdmin();
        }

        // Admins of the platform have a panel of their own.
        return $this->isActiveLogin() && ($this->account?->isOpen() ?? ! $this->is_platform_admin);
    }

    public function getTenants(Panel $panel): Collection
    {
        return $this->accessibleCompanies()->with('account')->orderBy('name')->get();
    }

    public function canAccessTenant(Model $tenant): bool
    {
        return $tenant instanceof Company && $this->accessibleCompanies()->whereKey($tenant->getKey())->exists();
    }

    /**
     * Companies the user may open: all of the account they own, and those assigned to them by other subscribers (T-279).
     * Every check of "may this user open this company?" goes through here.
     *
     * @return Builder<Company>
     */
    public function accessibleCompanies(): Builder
    {
        return Company::query()->where(fn (Builder $q) => $q
            ->where('companies.account_id', $this->hasOwnAccount() ? $this->account_id : 0)
            ->orWhereHas('members', fn (Builder $m) => $m->whereKey($this->activeMemberships()->pluck('id')->all())));
    }
}
