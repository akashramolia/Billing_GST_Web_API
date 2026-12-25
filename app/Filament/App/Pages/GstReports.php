<?php

declare(strict_types=1);

namespace App\Filament\App\Pages;

/** GST utility: ITC and output registers, rate-wise totals. */
class GstReports extends Reports
{
    protected static ?string $section = 'gst';

    protected static ?string $slug = 'reports/gst';
}
