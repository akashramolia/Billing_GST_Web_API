<?php

declare(strict_types=1);

namespace App\Domain\Saas;

use App\Domain\Exceptions\DomainException;
use App\Models\Account;
use App\Models\Plan;
use App\Models\User;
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
     * @param  array{name: string, business_name: string, email: string, mobile?: string|null, password?: string|null, plan_id?: int|string|null}  $data
     */
    public function create(User $admin, array $data): Account
    {
        $sendInvite = empty($data['password']);

        $user = DB::transaction(function () use ($data): User {
            $user = $this->provisioner->register([
                'name' => $data['name'],
                'business_name' => $data['business_name'],
                'email' => $data['email'],
                'mobile' => $data['mobile'] ?? null,
                'password' => empty($data['password']) ? Str::password(32) : (string) $data['password'],
            ]);
            $user->forceFill(['email_verified_at' => now()])->save();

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
        $account->update(['status' => Account::STATUS_SUSPENDED]);
        $account->users()->each(fn (User $u) => $u->tokens()->delete());
        activity('admin')->performedOn($account)->causedBy($admin)->withProperties(['reason' => $reason])->log('suspended');
    }

    public function reactivate(User $admin, Account $account): void
    {
        $account->update(['status' => Account::STATUS_ACTIVE]);
        activity('admin')->performedOn($account)->causedBy($admin)->log('reactivated');
    }

    /** The user an admin logs in as: the account's first (owner) user. */
    public function impersonationTarget(Account $account): User
    {
        if ($account->isSuspended() || $account->deletion_requested_at !== null) {
            throw new DomainException('This subscriber is suspended or scheduled for deletion. Reactivate it first.');
        }
        $owner = $account->users()->orderBy('id')->first();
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
        $owner = $this->impersonationTarget($account);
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

    /** Admin behind an impersonation token, or null when the token is a normal one. */
    public static function impersonatorFromTokenName(mixed $name): ?User
    {
        if (! is_string($name) || ! str_starts_with($name, self::IMPERSONATION_TOKEN_PREFIX)) {
            return null;
        }
        $admin = User::query()->find((int) substr($name, strlen(self::IMPERSONATION_TOKEN_PREFIX)));

        return $admin !== null && $admin->is_platform_admin ? $admin : null;
    }
}
