<?php

declare(strict_types=1);

namespace App\Filament\App\Support;

use App\Domain\Reports\Dashboard;
use App\Support\Tenancy\CurrentCompany;
use Illuminate\Support\Facades\Cache;

/** Dashboard numbers for the current company and the panel's financial year (WorkingYear), cached for 60 s per request burst. */
final class DashboardData
{
    /** @return array<string, mixed> */
    public static function get(): array
    {
        $companyId = app(CurrentCompany::class)->id();
        $fy = WorkingYear::get();

        return Cache::remember('dash:'.$companyId.':'.($fy->id ?? 0).':'.now()->format('YmdHi'), 60, function () use ($fy): array {
            if ($fy === null) {
                return ['tiles' => [], 'charts' => ['monthly_sales' => [], 'monthly_gst' => []], 'low_stock' => []];
            }

            return app(Dashboard::class)->build($fy->start_date->toDateString(), $fy->end_date->toDateString());
        });
    }
}
