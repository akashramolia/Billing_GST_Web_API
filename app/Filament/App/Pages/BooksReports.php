<?php

declare(strict_types=1);

namespace App\Filament\App\Pages;

use BackedEnum;
use Filament\Support\Icons\Heroicon;

/** Reports menu → Books & registers (T-141). */
class BooksReports extends Reports
{
    protected static ?string $section = 'books';

    protected static ?string $slug = 'reports/books';

    protected static ?string $navigationLabel = 'Books & registers';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBookOpen;

    protected static ?int $navigationSort = 3;
}
