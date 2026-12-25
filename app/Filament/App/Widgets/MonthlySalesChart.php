<?php

declare(strict_types=1);

namespace App\Filament\App\Widgets;

use App\Domain\Access\Access;
use App\Filament\App\Support\DashboardData;
use Filament\Widgets\ChartWidget;

/** Monthly sales vs purchase for the financial year (T-101). */
class MonthlySalesChart extends ChartWidget
{
    protected static ?int $sort = 2;

    protected ?string $heading = 'Monthly sales and purchase';

    public static function canView(): bool
    {
        return Access::can('dashboard.view');
    }

    protected function getType(): string
    {
        return 'bar';
    }

    protected function getData(): array
    {
        $m = DashboardData::get()['charts']['monthly_sales'];

        return [
            'datasets' => [
                ['label' => 'Sales', 'data' => array_map(fn ($r) => (float) $r['sales'], $m), 'backgroundColor' => '#2563eb'],
                ['label' => 'Purchase', 'data' => array_map(fn ($r) => (float) $r['purchase'], $m), 'backgroundColor' => '#94a3b8'],
            ],
            'labels' => array_map(fn ($r) => substr($r['month'], 0, 3), $m),
        ];
    }
}
