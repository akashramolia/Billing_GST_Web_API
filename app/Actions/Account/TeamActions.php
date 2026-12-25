<?php

declare(strict_types=1);

namespace App\Actions\Account;

use App\Domain\Access\Permissions;
use App\Domain\Accounting\Audit;
use App\Domain\Exceptions\DomainException;
use App\Domain\Saas\PlanGate;
use App\Http\Controllers\Api\V1\AuthController;
use App\Models\Account;
use App\Models\AccountMember;
use App\Models\AccountRole;
use App\Models\User;
use App\Notifications\AddedToBusinessNotification;
use App\Notifications\LoginDetailsNotification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;

/** The owner's users and roles (module 30), shared by the web panel and the API. Every method checks the owner itself. */
final class TeamActions
{
    public function __construct(private readonly PlanGate $gate) {}

    /**
     * Adds a person by email. Someone new gets a login and an email with it and a generated password; someone
     * who already has a login keeps it and gets an email that they were added (T-279).
     *
     * @param  array{name: string, email: string, mobile: string, account_role_id: int|string, company_ids?: array<int|string>}  $data
     */
    public function addUser(User $owner, array $data): AccountMember
    {
        $account = $this->account($owner);
        if (! $this->gate->allows($account, 'add_user')) {
            throw DomainException::notInPlan('Your plan does not allow more users.');
        }
        $role = $this->role($account, (int) $data['account_role_id']);
        $companies = $this->companies($account, $data['company_ids'] ?? []);
        $email = Str::lower(trim($data['email']));
        $user = User::query()->where('email', $email)->first();
        if ($user !== null) {
            $this->assertCanJoin($account, $user);
        } elseif (User::query()->where('mobile', $data['mobile'])->exists()) {
            throw self::invalid('mobile', AuthController::MOBILE_MESSAGES['mobile.unique']);
        }
        // Letters and digits only, so that it survives any mail program and is easy to type.
        $password = $user === null ? Str::password(10, symbols: false) : null;

        $member = DB::transaction(function () use ($account, $role, $companies, $data, $email, $password, &$user): AccountMember {
            if ($user === null) {
                $user = User::query()->make(['name' => $data['name'], 'email' => $email, 'mobile' => $data['mobile'], 'password' => $password]);
                // Only the owner of the mailbox gets the password.
                $user->forceFill(['is_owner' => false, 'is_active' => true, 'email_verified_at' => now()])->save();
            }
            $member = $account->members()->make(['name' => $data['name'], 'mobile' => $data['mobile']]);
            $member->forceFill(['user_id' => $user->id, 'account_role_id' => $role->id])->save();
            $member->companies()->sync($companies);
            Audit::saved($member, null);

            return $member;
        });
        $names = $member->companies()->pluck('companies.name')->all();
        $user->notify($password !== null
            ? new LoginDetailsNotification($account->name, $names, $role->name, $password)
            : new AddedToBusinessNotification($account->name, $names, $role->name));

        return $member->setRelation('user', $user);
    }

    /** @param array{name?: string, mobile?: string, account_role_id?: int|string, company_ids?: array<int|string>, is_active?: bool} $data */
    public function updateUser(User $owner, AccountMember $member, array $data): AccountMember
    {
        $account = $this->account($owner);
        $this->assertMember($account, $member);
        $companies = array_key_exists('company_ids', $data) ? $this->companies($account, $data['company_ids']) : null;
        $before = Audit::snapshot($member);
        $member->fill(array_intersect_key($data, array_flip(['name', 'mobile'])));
        if (isset($data['account_role_id'])) {
            $member->forceFill(['account_role_id' => $this->role($account, (int) $data['account_role_id'])->id]);
        }
        if (isset($data['is_active'])) {
            $member->forceFill(['is_active' => (bool) $data['is_active']]);
        }
        $new = DB::transaction(function () use ($member, $companies): array {
            $member->save();

            return $companies === null ? [] : $member->companies()->sync($companies)['attached'];
        });
        $member->unsetRelation('role')->unsetRelation('companies');
        Audit::saved($member, $before);
        if ($new !== [] && $member->is_active) {
            $names = $member->companies()->whereKey($new)->pluck('companies.name')->all();
            $member->user?->notify(new AddedToBusinessNotification($account->name, $names, (string) $member->role?->name));
        }

        return $member;
    }

    /** They can no longer open this subscriber's companies. The login stays: it may be in use for others. */
    public function removeUser(User $owner, AccountMember $member): void
    {
        $this->assertMember($this->account($owner), $member);
        DB::transaction(function () use ($member): void {
            Audit::deleted($member);
            $member->delete();
        });
    }

    public function sendPasswordLink(User $owner, AccountMember $member): void
    {
        $this->assertMember($this->account($owner), $member);
        if (! $member->is_active) {
            throw new DomainException('Turn this user on first.', 'VALIDATION_FAILED');
        }
        if (Password::sendResetLink(['email' => $member->user?->email]) === Password::RESET_THROTTLED) {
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

    private function assertMember(Account $account, AccountMember $member): void
    {
        abort_if($member->account_id !== $account->id, 404);
    }

    private function assertCanJoin(Account $account, User $user): void
    {
        if ($user->account_id === $account->id) {
            throw self::invalid('email', 'This is the login of the owner, who already opens every company.');
        }
        if ($account->members()->where('user_id', $user->id)->exists()) {
            throw self::invalid('email', 'This person is already in your list of users. Edit them there.');
        }
        if ($user->is_platform_admin) {
            throw self::invalid('email', 'This email can not be added. Use another email.');
        }
    }

    private static function invalid(string $field, string $message): DomainException
    {
        return new DomainException($message, 'VALIDATION_FAILED', [$field => [$message]]);
    }
}
