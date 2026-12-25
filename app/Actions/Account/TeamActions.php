<?php

declare(strict_types=1);

namespace App\Actions\Account;

use App\Domain\Access\Permissions;
use App\Domain\Accounting\Audit;
use App\Domain\Exceptions\DomainException;
use App\Domain\Saas\PlanGate;
use App\Models\Account;
use App\Models\AccountRole;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;

/** The owner's users and roles (module 30), shared by the web panel and the API. Every method checks the owner itself. */
final class TeamActions
{
    public function __construct(private readonly PlanGate $gate) {}

    /**
     * Without a password the user gets an email with a link to set one.
     *
     * @param  array{name: string, email: string, mobile?: string|null, password?: string|null, account_role_id: int|string, company_ids?: array<int|string>}  $data
     */
    public function addUser(User $owner, array $data): User
    {
        $account = $this->account($owner);
        if (! $this->gate->allows($account, 'add_user')) {
            throw DomainException::notInPlan('Your plan does not allow more users.');
        }
        $role = $this->role($account, (int) $data['account_role_id']);
        $companies = $this->companies($account, $data['company_ids'] ?? []);
        $email = Str::lower(trim($data['email']));
        if (User::query()->where('email', $email)->exists()) {
            throw new DomainException('This email already has a login. Use another email.', 'VALIDATION_FAILED', ['email' => ['This email already has a login. Use another email.']]);
        }
        $invite = empty($data['password']);

        $user = DB::transaction(function () use ($account, $role, $companies, $data, $email, $invite): User {
            $user = User::query()->make([
                'account_id' => $account->id, 'name' => $data['name'], 'email' => $email, 'mobile' => $data['mobile'] ?? null,
                'password' => $invite ? Str::password(32) : (string) $data['password'],
            ]);
            // The owner vouches for the email, as an admin does for a subscriber they add.
            $user->forceFill(['account_role_id' => $role->id, 'is_owner' => false, 'is_active' => true, 'email_verified_at' => now()])->save();
            $user->assignedCompanies()->sync($companies);
            Audit::saved($user, null);

            return $user;
        });
        if ($invite) {
            Password::sendResetLink(['email' => $user->email]);
        }

        return $user;
    }

    /** @param array{name?: string, mobile?: string|null, account_role_id?: int|string, company_ids?: array<int|string>, is_active?: bool} $data */
    public function updateUser(User $owner, User $user, array $data): User
    {
        $account = $this->account($owner);
        $this->assertMember($account, $user);
        $companies = array_key_exists('company_ids', $data) ? $this->companies($account, $data['company_ids']) : null;
        $before = Audit::snapshot($user);
        $user->fill(array_intersect_key($data, array_flip(['name', 'mobile'])));
        if (isset($data['account_role_id'])) {
            $user->forceFill(['account_role_id' => $this->role($account, (int) $data['account_role_id'])->id]);
        }
        if (isset($data['is_active'])) {
            $user->forceFill(['is_active' => (bool) $data['is_active']]);
        }
        DB::transaction(function () use ($user, $companies): void {
            $user->save();
            if ($companies !== null) {
                $user->assignedCompanies()->sync($companies);
                $user->unsetRelation('assignedCompanies');
            }
        });
        if ($user->is_active === false) {
            $user->tokens()->delete();
        }
        $user->unsetRelation('role');
        Audit::saved($user, $before);

        return $user;
    }

    /** The login ends and its email is free again; the name stays in the History of what the user entered. */
    public function removeUser(User $owner, User $user): void
    {
        $this->assertMember($this->account($owner), $user);
        DB::transaction(function () use ($user): void {
            Audit::deleted($user);
            Password::deleteToken($user);
            $user->tokens()->delete();
            $user->assignedCompanies()->detach();
            $user->forceFill([
                'removed_at' => now(), 'is_active' => false, 'account_role_id' => null, 'mobile' => null,
                'email' => 'removed.'.$user->id.'@users.invalid', 'password' => Str::password(32), 'remember_token' => null,
            ])->save();
        });
    }

    public function sendPasswordLink(User $owner, User $user): void
    {
        $this->assertMember($this->account($owner), $user);
        if (! $user->isActiveMember()) {
            throw new DomainException('Turn this user on first.', 'VALIDATION_FAILED');
        }
        if (Password::sendResetLink(['email' => $user->email]) === Password::RESET_THROTTLED) {
            throw new DomainException('A link was sent just now. Wait a minute before sending another.', 'RATE_LIMITED');
        }
    }

    /** @param array{name?: string, permissions?: array<mixed>} $data */
    public function saveRole(User $owner, array $data, ?AccountRole $role = null): AccountRole
    {
        $account = $this->account($owner);
        if ($role !== null) {
            $this->role($account, $role->id);
        }
        $name = trim((string) ($data['name'] ?? $role->name ?? ''));
        if ($name === '') {
            throw new DomainException('Enter a name for the role.', 'VALIDATION_FAILED', ['name' => ['Enter a name for the role.']]);
        }
        if ($account->roles()->where('name', $name)->when($role !== null, fn ($q) => $q->whereKeyNot($role?->id))->exists()) {
            throw new DomainException('There is already a role with this name.', 'VALIDATION_FAILED', ['name' => ['There is already a role with this name.']]);
        }
        $permissions = Permissions::clean($data['permissions'] ?? $role->permissions ?? []);
        if ($permissions === []) {
            throw new DomainException('Tick at least one thing this role may do.', 'VALIDATION_FAILED', ['permissions' => ['Tick at least one thing this role may do.']]);
        }
        $before = $role !== null ? Audit::snapshot($role) : null;
        $role ??= $account->roles()->make();
        // Areas with nothing ticked are kept as empty lists, so History shows what was taken away.
        $role->fill(['name' => $name, 'permissions' => array_replace(array_fill_keys(array_keys(Permissions::AREAS), []), $permissions)])->save();
        Audit::saved($role, $before);

        return $role;
    }

    public function deleteRole(User $owner, AccountRole $role): void
    {
        $this->role($this->account($owner), $role->id);
        $users = $role->users()->count();
        if ($users > 0) {
            throw new DomainException($users === 1 ? 'One user has this role. Give them another role first.' : "{$users} users have this role. Give them another role first.", 'ROLE_IN_USE');
        }
        Audit::deleted($role);
        $role->delete();
    }

    private function account(User $owner): Account
    {
        if (! $owner->allows(Permissions::OWNER)) {
            throw new DomainException('Only the owner of the account can manage users and roles.', 'FORBIDDEN');
        }

        return $owner->account()->firstOrFail();
    }

    private function role(Account $account, int $id): AccountRole
    {
        return $account->roles()->find($id) ?? throw new DomainException('Choose a role.', 'VALIDATION_FAILED', ['account_role_id' => ['Choose a role.']]);
    }

    /**
     * At least one company, once the account has any.
     *
     * @param  array<int|string>  $ids
     * @return list<int>
     */
    private function companies(Account $account, array $ids): array
    {
        $ids = array_values(array_unique(array_map(intval(...), $ids)));
        $own = array_values(array_intersect($account->companies()->pluck('id')->map(fn ($id): int => (int) $id)->all(), $ids));
        if (count($own) !== count($ids) || ($ids === [] && $account->companies()->exists())) {
            throw new DomainException('Choose at least one company for this user.', 'VALIDATION_FAILED', ['company_ids' => ['Choose at least one company for this user.']]);
        }

        return $own;
    }

    private function assertMember(Account $account, User $user): void
    {
        abort_if($user->account_id !== $account->id || $user->removed_at !== null, 404);
        if ($user->isOwner()) {
            throw new DomainException('The owner always has full access and cannot be changed here.', 'FORBIDDEN');
        }
    }
}
