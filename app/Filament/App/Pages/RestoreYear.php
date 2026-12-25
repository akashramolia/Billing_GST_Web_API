<?php

declare(strict_types=1);

namespace App\Filament\App\Pages;

/** Yearly restore: the same steps as Company restore, for the ZIP of one financial year. */
class RestoreYear extends RestoreCompany
{
    protected static ?string $navigationLabel = 'Yearly restore';

    protected static ?int $navigationSort = 4;

    protected static ?string $title = 'Yearly restore';

    protected static ?string $slug = 'restore-year';
}
