<?php

declare(strict_types=1);

namespace App\Domain\Saas;

use App\Domain\Access\Permissions;
use App\Models\Account;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/** Sign-up: account → owner user → free subscription, in one transaction (module 01). */
final class AccountProvisioner
{
    /** @param array{name: string, business_name: string, email: string, mobile?: string|null, password: string} $data */
    public function register(array $data): User
    {
        return DB::transaction(function () use ($data): User {
            $plan = Plan::query()->where('code', 'free')->firstOrFail();

            $account = Account::query()->create([
                'name' => $data['business_name'],
                'email' => $data['email'],
                'mobile' => $data['mobile'] ?? null,
                'status' => Account::STATUS_ACTIVE,
                'plan_id' => $plan->id,
            ]);

            Subscription::query()->create([
                'account_id' => $account->id,
                'plan_id' => $plan->id,
                'status' => 'active',
                'starts_at' => now(),
                'ends_at' => null,
            ]);

            foreach (Permissions::defaults() as $name => $permissions) {
                $account->roles()->create(['name' => $name, 'permissions' => $permissions]);
            }

            $user = User::query()->make([
                'account_id' => $account->id,
                'name' => $data['name'],
                'email' => $data['email'],
                'mobile' => $data['mobile'] ?? null,
                'password' => $data['password'],
            ]);
            $user->forceFill(['is_owner' => true])->save();

            return $user;
        });
    }
}
