<?php

declare(strict_types=1);

namespace App\Domain\Saas;

use App\Models\Account;
use App\Models\AccountMember;
use App\Models\Company;
use App\Models\User;
use App\Models\Voucher;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/** Admin dashboard numbers, scoped to the admin's subscribers for group admins (T-043, T-04A). */
final class AdminStats
{
    /** @return list<array{key: string, label: string, value: string}> */
    public function tiles(User $admin): array
    {
        $accounts = fn () => Account::query()->managedBy($admin);
        $accountIds = $accounts()->pluck('id');
        $companyIds = Company::query()->withoutGlobalScopes()->whereIn('account_id', $accountIds)->pluck('id');
        $vouchers = fn () => Voucher::query()->withoutGlobalScopes()->whereIn('company_id', $companyIds);

        $tiles = [
            ['subscribers', 'Subscribers', $accountIds->count()],
            ['new_7_days', 'New in 7 days', $accounts()->where('created_at', '>=', now()->subDays(7))->count()],
            ['suspended', 'Suspended', $accounts()->where('status', Account::STATUS_SUSPENDED)->count()],
            ['deletion_requested', 'Deletion requested', $accounts()->whereNotNull('deletion_requested_at')->count()],
            ['users', 'Users', User::query()->whereNull('removed_at')->whereIn('account_id', $accountIds)->count() + AccountMember::query()->whereIn('account_id', $accountIds)->count()],
            ['companies', 'Companies', $companyIds->count()],
            ['vouchers_today', 'Vouchers today', $vouchers()->whereDate('created_at', today())->count()],
            ['vouchers_total', 'Vouchers total', $vouchers()->count()],
        ];
        if ($admin->isSuperAdmin()) {
            $tiles[] = ['group_admins', 'Group admins', User::query()->where('admin_role', User::ROLE_GROUP)->count()];
            $tiles[] = ['failed_jobs', 'Failed jobs', DB::table('failed_jobs')->count()];
            $last = collect(Storage::disk('local')->allFiles('billing'))->sort()->last();
            $tiles[] = ['last_backup', 'Last backup', $last ? basename((string) $last) : 'none yet'];
        }

        return array_map(fn (array $t) => ['key' => $t[0], 'label' => $t[1], 'value' => (string) $t[2]], $tiles);
    }
}
