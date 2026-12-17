<?php

declare(strict_types=1);

namespace App\Filament\Admin\Widgets;

use App\Domain\Saas\AdminStats;
use App\Filament\Support\Records;
use App\Models\User;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

/** Admin dashboard (module 02, T-043/T-044); scoped for group admins (T-04A). */
class PlatformStats extends StatsOverviewWidget
{
    protected function getStats(): array
    {
        return array_map(function (array $t): Stat {
            $stat = Stat::make($t['label'], $t['value']);

            return match ($t['key']) {
                'failed_jobs' => $stat->color($t['value'] !== '0' ? 'danger' : 'success'),
                'last_backup' => $stat->color($t['value'] !== 'none yet' ? 'success' : 'warning'),
                default => $stat,
            };
        }, app(AdminStats::class)->tiles(Records::as(auth()->user(), User::class)));
    }
}
