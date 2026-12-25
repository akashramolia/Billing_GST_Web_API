<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Account;
use App\Models\Company;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/** T-042: permanently delete accounts 30 days after the owner asked for deletion. */
final class PurgeDeletedAccounts extends Command
{
    protected $signature = 'billing:purge-deleted-accounts {--days=30}';

    protected $description = 'Permanently delete accounts whose deletion was requested more than N days ago';

    public function handle(): int
    {
        $cutoff = now()->subDays((int) $this->option('days'));
        $count = 0;
        Account::query()->whereNotNull('deletion_requested_at')->where('deletion_requested_at', '<=', $cutoff)
            ->each(function (Account $account) use (&$count): void {
                DB::transaction(function () use ($account): void {
                    $companyIds = Company::withTrashed()->where('account_id', $account->id)->pluck('id');
                    foreach ($companyIds as $id) {
                        Storage::disk('local')->deleteDirectory('companies/'.$id);
                        Storage::disk('local')->deleteDirectory('imports/'.$id);
                    }
                    // Company child tables cascade on delete (see migrations).
                    Company::withTrashed()->whereIn('id', $companyIds)->forceDelete();
                    $staff = $account->members()->pluck('user_id');
                    $account->members()->delete();
                    // The people who worked only here go too.
                    User::query()->where('account_id', $account->id)
                        ->orWhere(fn (Builder $q) => $q->whereKey($staff)->whereNull('account_id')->where('is_platform_admin', false)->whereDoesntHave('memberships'))->each(function (User $user): void {
                            $user->tokens()->delete();
                            $user->delete();
                        });
                    $account->subscription()->delete();
                    $account->delete();
                });
                $count++;
            });
        $this->info("Purged {$count} account(s).");

        return self::SUCCESS;
    }
}
