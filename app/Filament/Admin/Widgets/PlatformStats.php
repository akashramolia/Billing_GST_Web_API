<?php

declare(strict_types=1);

namespace App\Filament\Admin\Widgets;

use App\Models\Account;
use App\Models\Company;
use App\Models\User;
use App\Models\Voucher;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/** Admin dashboard (module 02, T-043/T-044). */
class PlatformStats extends StatsOverviewWidget
{
    protected function getStats(): array
    {
        $failedJobs = DB::table('failed_jobs')->count();
        $lastBackup = collect(Storage::disk('local')->allFiles('billing'))->sort()->last();

        return [
            Stat::make('Subscribers', (string) Account::query()->count())->description(Account::query()->where('created_at', '>=', now()->subDays(7))->count().' new in 7 days'),
            Stat::make('Suspended', (string) Account::query()->where('status', Account::STATUS_SUSPENDED)->count()),
            Stat::make('Users', (string) User::query()->whereNotNull('account_id')->count()),
            Stat::make('Companies', (string) Company::query()->count()),
            Stat::make('Vouchers today', (string) Voucher::query()->whereDate('created_at', today())->count()),
            Stat::make('Vouchers total', (string) Voucher::query()->count()),
            Stat::make('Failed jobs', (string) $failedJobs)->color($failedJobs > 0 ? 'danger' : 'success'),
            Stat::make('Last backup', $lastBackup ? basename((string) $lastBackup) : 'none yet')->color($lastBackup ? 'success' : 'warning'),
        ];
    }
}
