<?php

declare(strict_types=1);

namespace App\Domain\Reports;

use App\Domain\Gst\Returns\ReturnPeriod;
use App\Models\Company;
use App\Support\Tenancy\CurrentCompany;

/** Reports of the GST utility menu that cover a return month instead of two dates (module 27). filters: return_month, return_type */
abstract class GstReturnReport extends Report
{
    /** Things to correct, shown above the rows. @var list<string> */
    protected array $notes = [];

    protected function period(array $f): ReturnPeriod
    {
        return ReturnPeriod::make($f['return_month'] ?? null, $f['return_type'] ?? null);
    }

    protected function company(): Company
    {
        return app(CurrentCompany::class)->require();
    }

    protected function normalize(array $filters): array
    {
        $period = $this->period($filters);

        return ['from' => $period->from->toDateString(), 'to' => $period->to->toDateString(), 'return_month' => $period->month(), 'return_type' => $period->type, 'fy' => null] + $filters;
    }

    public function run(array $filters): array
    {
        [$rows, $meta] = parent::run($filters);
        $meta['notes'] = $this->notes;
        $meta['period_label'] = $this->period($meta['filters'])->label();

        return [$rows, $meta];
    }
}
