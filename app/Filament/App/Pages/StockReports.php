<?php

declare(strict_types=1);

namespace App\Filament\App\Pages;

use BackedEnum;
use Filament\Support\Icons\Heroicon;

/** Reports menu → Stock (T-141). */
class StockReports extends Reports
{
    protected static ?string $section = 'stock';

    protected static ?string $slug = 'reports/stock';

    protected static ?string $navigationLabel = 'Stock';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCube;

    protected static ?int $navigationSort = 2;
}
