<?php

declare(strict_types=1);

namespace App\Filament\App\Pages;

use App\Domain\Import\MeeshoImporter;
use Illuminate\Support\Facades\Storage;

/** Meesho sales less returns (module 30). */
class ImportMeesho extends ImportOnlineSales
{
    protected static ?string $navigationLabel = 'Import Meesho sales';

    protected static ?int $navigationSort = 4;

    protected static ?string $title = 'Import Meesho sales';

    protected static function importer(): MeeshoImporter
    {
        return app(MeeshoImporter::class);
    }

    protected function fileFields(): array
    {
        return [
            self::upload('file')->label('Sales file (tcs_sales.xlsx)')->required()
                ->helperText('From the Meesho supplier panel: Payments, Download, GST report. Unzip it first.'),
            self::upload('returns_file')->label('Sales return file (tcs_sales_return.xlsx)')
                ->helperText('Leave empty only if the month had no returns.'),
        ];
    }

    protected function keepReturns(array $state, string $path): bool
    {
        if (empty($state['returns_file'])) {
            return false;
        }

        return Storage::disk('local')->move((string) $state['returns_file'], MeeshoImporter::returnsPath($path));
    }
}
