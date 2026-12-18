<?php

declare(strict_types=1);

namespace App\Filament\App\Pages;

use BackedEnum;
use Filament\Support\Icons\Heroicon;

/** Reports menu → Final accounts (T-141). */
class FinalAccountsReports extends Reports
{
    protected static ?string $section = 'final';

    protected static ?string $slug = 'reports/final';

    protected static ?string $navigationLabel = 'Final accounts';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedScale;

    protected static ?int $navigationSort = 4;
}
