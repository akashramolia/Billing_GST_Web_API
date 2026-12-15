<?php

declare(strict_types=1);

namespace App\Filament\App\Support;

use App\Domain\Reports\Dashboard;
use App\Models\FinancialYear;
use App\Support\Tenancy\CurrentCompany;
use Illuminate\Support\Facades\Cache;

/** Dashboard numbers for the current company and FY, cached for 60 s per request burst. */
final class DashboardData
{
    /** @return array<string, mixed> */
    public static function get(): array
    {
        $companyId = app(CurrentCompany::class)->id();

        return Cache::remember('dash:'.$companyId.':'.now()->format('YmdHi'), 60, function (): array {
            $fy = FinancialYear::query()->where('start_date', '<=', now()->toDateString())->where('end_date', '>=', now()->toDateString())->first()
                ?? FinancialYear::query()->orderByDesc('start_date')->first();
            if ($fy === null) {
                return ['tiles' => [], 'charts' => ['monthly_sales' => [], 'monthly_gst' => []], 'low_stock' => []];
            }

            return app(Dashboard::class)->build($fy->start_date->toDateString(), $fy->end_date->toDateString());
        });
    }
}
