<?php

declare(strict_types=1);

namespace App\Filament\App\Pages;

use BackedEnum;
use Filament\Support\Icons\Heroicon;

/** Reports menu → Sales & purchase (T-141). */
class SalesPurchaseReports extends Reports
{
    protected static ?string $section = 'sales';

    protected static ?string $slug = 'reports/sales';

    protected static ?string $navigationLabel = 'Sales & purchase';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedReceiptPercent;

    protected static ?int $navigationSort = 1;
}
