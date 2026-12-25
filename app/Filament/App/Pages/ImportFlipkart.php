<?php

declare(strict_types=1);

namespace App\Filament\App\Pages;

use App\Domain\Import\FlipkartImporter;

/** Flipkart sales less returns (module 31). */
class ImportFlipkart extends ImportOnlineSales
{
    protected static ?string $navigationLabel = 'Import Flipkart sales';

    protected static ?int $navigationSort = 5;

    protected static ?string $title = 'Import Flipkart sales';

    protected static function importer(): FlipkartImporter
    {
        return app(FlipkartImporter::class);
    }

    protected function fileFields(): array
    {
        return [
            self::upload('file')->label('Flipkart sales report (.xlsx)')->required()
                ->helperText('The monthly Sales Report with the Event Type column. Sales and returns are in this one file.'),
        ];
    }
}
