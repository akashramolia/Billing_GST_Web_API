<?php

declare(strict_types=1);

namespace App\Models;

use App\Domain\Access\Permissions;
use Database\Factories\UserFactory;
use Filament\Models\Contracts\FilamentUser;
use Filament\Models\Contracts\HasTenants;
use Filament\Panel;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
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

    public const TURNED_OFF = 'Your login has been turned off. Contact the owner of the business.';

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
     * Role of a user the owner added (module 30); the owner has none and may do everything.
     *
     * @return BelongsTo<AccountRole, $this>
     */
    public function role(): BelongsTo
    {
        return $this->belongsTo(AccountRole::class, 'account_role_id');
    }

    /** A user of the business whom the owner has not turned off or removed. */
    public function isActiveMember(): bool
    {
        return $this->account_id !== null && $this->is_active !== false && $this->removed_at === null;
    }

    public function isOwner(): bool
    {
        return $this->is_owner === true && $this->account_id !== null;
    }

    /**
     * May this user do it inside their own account? See Permissions for the names.
     *
     * @param  string  $permission  "area.action", a Permissions constant, or several joined with "|" of which one is enough
     */
    public function allows(string $permission): bool
    {
        if (! $this->isActiveMember()) {
            return false;
        }
        if ($this->isOwner()) {
            return true;
        }
        foreach (explode('|', $permission) as $one) {
            if ($one === Permissions::ANY) {
                return true;
            }
            foreach ($one === Permissions::LOOKUP ? Permissions::lookups() : [$one] as $p) {
                [$area, $action] = explode('.', $p) + [1 => ''];
                if ($this->loadMissing('role')->role?->allows($area, $action)) {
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
            ! $this->isActiveMember() => [],
            $this->isOwner() => Permissions::everything(),
            default => Permissions::clean($this->loadMissing('role')->role->permissions ?? []),
        };
    }

    public function canAccessPanel(Panel $panel): bool
    {
        if ($panel->getId() === 'admin') {
            return $this->isAdmin();
        }

        return $this->isActiveMember() && $this->account !== null && ! $this->account->isSuspended() && $this->account->deletion_requested_at === null;
    }

    public function getTenants(Panel $panel): Collection
    {
        return $this->accessibleCompanies()->orderBy('id')->get();
    }

    public function canAccessTenant(Model $tenant): bool
    {
        return $tenant instanceof Company && $this->accessibleCompanies()->whereKey($tenant->getKey())->exists();
    }

    /**
     * Companies the user may open: the owner all of the account, anyone else only those assigned to them (T-276).
     * Every check of "may this user open this company?" goes through here.
     *
     * @return Builder<Company>
     */
    public function accessibleCompanies(): Builder
    {
        return Company::query()->where('companies.account_id', $this->account_id ?? 0)
            ->when(! $this->isOwner(), fn (Builder $q) => $q->whereIn('companies.id', $this->assignedCompanies()->select('companies.id')));
    }

    /**
     * Companies the owner assigned to a user they added. Empty for the owner, who needs none.
     *
     * @return BelongsToMany<Company, $this>
     */
    public function assignedCompanies(): BelongsToMany
    {
        return $this->belongsToMany(Company::class)->orderBy('name');
    }
}
