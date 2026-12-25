<?php

declare(strict_types=1);

namespace App\Filament\App\Pages;

/** Admin report: sales, purchase and outstanding. */
class AdminReports extends Reports
{
    protected static ?string $section = 'admin';

    protected static ?string $slug = 'reports/sales';
}
