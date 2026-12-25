<?php

declare(strict_types=1);

namespace App\Filament\App\Widgets;

use App\Domain\Access\Access;
use App\Filament\App\Support\DashboardData;
use App\Support\Money;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

/** Dashboard tiles (module 18, T-100). */
class KeyNumbers extends StatsOverviewWidget
{
    protected static ?int $sort = 1;

    protected int|string|array $columnSpan = 'full';

    public static function canView(): bool
    {
        return Access::can('dashboard.view');
    }

    protected function getColumns(): int
    {
        return 4;
    }

    protected function getStats(): array
    {
        $counts = ['total_customers', 'total_suppliers', 'total_products', 'low_stock'];

        return array_map(function (array $t) use ($counts) {
            $value = in_array($t['key'], $counts, true) ? (string) $t['value'] : '₹ '.Money::format($t['value']);
            $stat = Stat::make($t['label'], $value);
            if (! empty($t['sub'])) {
                $stat = $stat->description($t['sub']);
            }

            return $t['key'] === 'low_stock' && (int) $t['value'] > 0 ? $stat->color('danger')->description('Below alert level') : $stat;
        }, DashboardData::get()['tiles']);
    }
}
