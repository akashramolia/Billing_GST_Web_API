<?php

declare(strict_types=1);

namespace App\Filament\App\Widgets;

use App\Domain\Access\Access;
use App\Filament\App\Support\DashboardData;
use Filament\Widgets\ChartWidget;

/** Monthly output GST (T-101). */
class MonthlyGstChart extends ChartWidget
{
    protected static ?int $sort = 3;

    protected ?string $heading = 'Monthly GST on sales';

    public static function canView(): bool
    {
        return Access::can('dashboard.view');
    }

    protected function getType(): string
    {
        return 'line';
    }

    protected function getData(): array
    {
        $m = DashboardData::get()['charts']['monthly_gst'];

        return [
            'datasets' => [
                ['label' => 'GST', 'data' => array_map(fn ($r) => round((float) $r['cgst'] + (float) $r['sgst'] + (float) $r['igst'], 2), $m), 'borderColor' => '#16a34a'],
            ],
            'labels' => array_map(fn ($r) => substr($r['month'], 0, 3), $m),
        ];
    }
}
