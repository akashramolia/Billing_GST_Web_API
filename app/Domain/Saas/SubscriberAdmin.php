<?php

declare(strict_types=1);

namespace App\Domain\Saas;

use App\Domain\Exceptions\DomainException;
use App\Domain\TallySync\Connections;
use App\Http\Controllers\Web\ImpersonationController;
use App\Models\Account;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use App\Support\Tenancy\CurrentCompany;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * Platform-admin actions on subscribers (module 02, T-046/T-047/T-049).
 * Used by the admin web panel and the admin API.
 */
final class SubscriberAdmin
{
    public const IMPERSONATION_TOKEN_PREFIX = 'impersonation:';

    public function __construct(private readonly AccountProvisioner $provisioner) {}

    /**
     * Create a subscriber (account + owner user) on behalf of the platform admin.
     * Owner email is marked verified. Without a password the owner gets a set-password email.
     *
     * A group admin's subscriber is always theirs and on the default plan; a super admin may pick
     * the plan and a group admin (admin_id).
     *
     * @param  array{name: string, business_name: string, email: string, mobile?: string|null, password?: string|null, plan_id?: int|string|null, admin_id?: int|string|null}  $data
     */
    public function create(User $admin, array $data): Account
    {
        if (! $admin->isAdmin()) {
            throw new DomainException('Admins only.', 'FORBIDDEN');
        }
        $sendInvite = empty($data['password']);
        if ($admin->isGroupAdmin()) {
            $data['plan_id'] = null;
            $data['admin_id'] = $admin->id;
        } elseif (! empty($data['admin_id'])) {
            $groupAdmin = User::query()->whereKey((int) $data['admin_id'])->where('admin_role', User::ROLE_GROUP)->first();
            if ($groupAdmin === null) {
                throw new DomainException('Pick a valid group admin.', 'VALIDATION_FAILED', ['admin_id' => ['Pick a valid group admin.']]);
            }
        }

        $user = DB::transaction(function () use ($data): User {
            $user = $this->provisioner->register([
                'name' => $data['name'],
                'business_name' => $data['business_name'],
                'email' => $data['email'],
                'mobile' => $data['mobile'] ?? null,
                'password' => empty($data['password']) ? Str::password(32) : (string) $data['password'],
            ]);
            $user->forceFill(['email_verified_at' => now()])->save();

            if (! empty($data['admin_id'])) {
                $user->account?->update(['admin_id' => (int) $data['admin_id']]);
            }
            if (! empty($data['plan_id'])) {
                $plan = Plan::query()->findOrFail((int) $data['plan_id']);
                $account = $user->account;
                if ($account !== null) {
                    $account->update(['plan_id' => $plan->id]);
                    $account->subscription?->update(['plan_id' => $plan->id]);
                }
            }

            return $user;
        });

        if ($sendInvite) {
            Password::sendResetLink(['email' => $user->email]);
        }

        /** @var Account $account */
        $account = $user->account()->firstOrFail();
        activity('admin')->performedOn($account)->causedBy($admin)
            ->withProperties(['invite_sent' => $sendInvite])->log('created');

        return $account;
    }

    public function suspend(User $admin, Account $account, ?string $reason = null): void
    {
        $this->assertManages($admin, $account);
        $account->update(['status' => Account::STATUS_SUSPENDED]);
        $account->users()->each(fn (User $u) => $u->tokens()->delete());
        activity('admin')->performedOn($account)->causedBy($admin)->withProperties(['reason' => $reason])->log('suspended');
    }

    public function reactivate(User $admin, Account $account): void
    {
        $this->assertManages($admin, $account);
        $account->update(['status' => Account::STATUS_ACTIVE]);
        activity('admin')->performedOn($account)->causedBy($admin)->log('reactivated');
    }

    /** Super admin: move a subscriber to a group admin, or back to none (T-04A). */
    public function assignAdmin(User $super, Account $account, ?int $groupAdminId): void
    {
        if (! $super->isSuperAdmin()) {
            throw new DomainException('Only the platform admin can assign group admins.', 'FORBIDDEN');
        }
        if ($groupAdminId !== null && ! User::query()->whereKey($groupAdminId)->where('admin_role', User::ROLE_GROUP)->exists()) {
            throw new DomainException('Pick a valid group admin.', 'VALIDATION_FAILED');
        }
        $account->update(['admin_id' => $groupAdminId]);
        activity('admin')->performedOn($account)->causedBy($super)->withProperties(['admin_id' => $groupAdminId])->log('group admin assigned');
    }

    /** Super admin: give a subscriber another plan (module 32). What they already entered stays, whatever the new plan allows. */
    public function setPlan(User $super, Account $account, Plan $plan): void
    {
        if (! $super->isSuperAdmin()) {
            throw new DomainException('Only the platform admin can change the plan.', 'FORBIDDEN');
        }
        $before = $account->plan;
        if ($before?->id === $plan->id) {
            return;
        }
        DB::transaction(function () use ($account, $plan): void {
            Subscription::query()->where('account_id', $account->id)->where('status', 'active')->update(['status' => 'ended', 'ends_at' => now()]);
            Subscription::query()->create(['account_id' => $account->id, 'plan_id' => $plan->id, 'status' => 'active', 'starts_at' => now()]);
            $account->update(['plan_id' => $plan->id]);
        });
        $account->setRelation('plan', $plan);
        activity('admin')->performedOn($account)->causedBy($super)->withProperties(['from' => $before?->name, 'to' => $plan->name])->log('plan changed');
    }

    /** Super admin: Tally sync on or off for one subscriber (module 24). */
    public function setTallySync(User $super, Account $account, bool $on): void
    {
        if (! $super->isSuperAdmin()) {
            throw new DomainException('Only the platform admin can turn on the Tally sync.', 'FORBIDDEN');
        }
        $account->update(['tally_sync' => $on]);
        foreach ($on ? [] : $account->companies()->get() as $company) {
            // Otherwise entries from Tally would stay read-only with no page left to disconnect on.
            app(CurrentCompany::class)->runAs($company, function () use ($company): void {
                $connections = app(Connections::class);
                $connections->disconnect($connections->for($company));
            });
        }
        activity('admin')->performedOn($account)->causedBy($super)->withProperties(['tally_sync' => $on])->log($on ? 'tally sync turned on' : 'tally sync turned off');
    }

    /** Turn the GST number lookup on or off for one subscriber (T-222, super admin only). */
    public function setGstLookup(User $super, Account $account, bool $on): void
    {
        if (! $super->isSuperAdmin()) {
            throw new DomainException('Only the platform admin can turn the GST lookup on or off.', 'FORBIDDEN');
        }
        $account->update(['gst_lookup' => $on]);
        activity('admin')->performedOn($account)->causedBy($super)->withProperties(['gst_lookup' => $on])->log($on ? 'GST lookup turned on' : 'GST lookup turned off');
    }

    /**
     * Create a group admin (super only). Without a password they get a set-password email.
     *
     * @param  array{name: string, email: string, mobile?: string|null, password?: string|null}  $data
     */
    public function createGroupAdmin(User $super, array $data): User
    {
        if (! $super->isSuperAdmin()) {
            throw new DomainException('Only the platform admin can create group admins.', 'FORBIDDEN');
        }
        $sendInvite = empty($data['password']);
        $user = User::query()->create([
            'name' => $data['name'],
            'email' => $data['email'],
            'mobile' => $data['mobile'] ?? null,
            'password' => $sendInvite ? Str::password(32) : (string) $data['password'],
        ]);
        $user->forceFill(['is_platform_admin' => true, 'admin_role' => User::ROLE_GROUP, 'is_active' => true, 'email_verified_at' => now()])->save();
        if ($sendInvite) {
            Password::sendResetLink(['email' => $user->email]);
        }
        activity('admin')->performedOn($user)->causedBy($super)->withProperties(['invite_sent' => $sendInvite])->log('group admin created');

        return $user;
    }

    /** @param array{name?: string, mobile?: string|null, is_active?: bool} $data */
    public function updateGroupAdmin(User $super, User $groupAdmin, array $data): User
    {
        if (! $super->isSuperAdmin() || $groupAdmin->admin_role !== User::ROLE_GROUP) {
            throw new DomainException('Only the platform admin can change group admins.', 'FORBIDDEN');
        }
        $groupAdmin->fill(array_intersect_key($data, array_flip(['name', 'mobile'])));
        if (array_key_exists('is_active', $data)) {
            $groupAdmin->forceFill(['is_active' => (bool) $data['is_active']]);
            if (! $data['is_active']) {
                $groupAdmin->tokens()->delete();
            }
        }
        $groupAdmin->save();
        activity('admin')->performedOn($groupAdmin)->causedBy($super)->withProperties($data)->log('group admin updated');

        return $groupAdmin;
    }

    /** Group admins may act only on their own subscribers; others look like they don't exist. */
    public function assertManages(User $admin, Account $account): void
    {
        if (! $account->isManagedBy($admin)) {
            throw (new ModelNotFoundException)->setModel(Account::class, [$account->id]);
        }
    }

    /** The user an admin logs in as: the account's first (owner) user. */
    public function impersonationTarget(Account $account, ?User $admin = null): User
    {
        if ($admin !== null) {
            $this->assertManages($admin, $account);
        }
        if ($account->isSuspended() || $account->deletion_requested_at !== null) {
            throw new DomainException('This subscriber is suspended or scheduled for deletion. Reactivate it first.');
        }
        $owner = $account->users()->orderByDesc('is_owner')->orderBy('id')->first();
        if ($owner === null) {
            throw new DomainException('This subscriber has no users.');
        }
        if ($owner->is_platform_admin) {
            throw new DomainException('Cannot impersonate a platform admin.', 'FORBIDDEN');
        }

        return $owner;
    }

    public function logImpersonation(User $admin, Account $account, string $event, string $channel): void
    {
        activity('admin')->performedOn($account)->causedBy($admin)->withProperties(['channel' => $channel])->log($event);
    }

    /**
     * API: short-lived Sanctum token for the account owner, named so it can be recognised.
     *
     * @return array{token: string, user: User}
     */
    public function issueImpersonationToken(User $admin, Account $account): array
    {
        $owner = $this->impersonationTarget($account, $admin);
        $token = $owner->createToken(self::IMPERSONATION_TOKEN_PREFIX.$admin->id, ['*'], now()->addHours(2));
        $this->logImpersonation($admin, $account, 'impersonation started', 'api');

        return ['token' => $token->plainTextToken, 'user' => $owner];
    }

    /** Admin behind the user's current impersonation token, or null (normal, transient or no token). */
    public static function impersonatorOf(?User $user): ?User
    {
        $token = $user?->currentAccessToken();

        return $token instanceof PersonalAccessToken ? self::impersonatorFromTokenName($token->name) : null;
    }

    /** Admin working as a subscriber in this request: web panel session or the app's impersonation token. */
    public static function currentImpersonator(): ?User
    {
        $user = auth()->user();
        if (! $user instanceof User) {
            return null;
        }
        $viaToken = self::impersonatorOf($user);
        if ($viaToken !== null) {
            return $viaToken;
        }
        $request = request();
        $id = $request->hasSession() ? $request->session()->get(ImpersonationController::SESSION_KEY) : null;
        $admin = is_numeric($id) ? User::query()->find((int) $id) : null;

        return $admin !== null && $admin->isAdmin() ? $admin : null;
    }

    /** Admin behind an impersonation token, or null when the token is a normal one. */
    public static function impersonatorFromTokenName(mixed $name): ?User
    {
        if (! is_string($name) || ! str_starts_with($name, self::IMPERSONATION_TOKEN_PREFIX)) {
            return null;
        }
        $admin = User::query()->find((int) substr($name, strlen(self::IMPERSONATION_TOKEN_PREFIX)));

        return $admin !== null && $admin->isAdmin() ? $admin : null;
    }
}
