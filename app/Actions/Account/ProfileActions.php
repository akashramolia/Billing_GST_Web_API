<?php

declare(strict_types=1);

namespace App\Actions\Account;

use App\Models\User;
use Illuminate\Support\Facades\DB;

/** Profile and account deletion (module 01), shared by the API and the web panel. */
final class ProfileActions
{
    public const OWNER_ONLY = 'Only the owner can delete the account.';

    /** @param array{name?: string, mobile?: string|null, theme?: string, business_name?: string} $data */
    public function update(User $user, array $data): User
    {
        return DB::transaction(function () use ($user, $data): User {
            $user->fill(array_intersect_key($data, array_flip(['name', 'mobile', 'theme'])))->save();
            if (isset($data['business_name']) && trim($data['business_name']) !== '' && $user->account !== null && $user->hasOwnAccount()) {
                $user->account->forceFill(['name' => trim($data['business_name'])])->save();
            }

            return $user;
        });
    }

    /** Schedules the account and all its companies for deletion in 30 days and signs out every device. */
    public function requestDeletion(User $user, string $via): void
    {
        abort_unless($user->hasOwnAccount(), 403, self::OWNER_ONLY);
        $account = $user->account;
        if ($account !== null && $account->deletion_requested_at === null) {
            $account->forceFill(['deletion_requested_at' => now()])->save();
            activity()->performedOn($account)->causedBy($user)->log("account deletion requested ({$via})");
        }
        $user->tokens()->delete();
    }
}
