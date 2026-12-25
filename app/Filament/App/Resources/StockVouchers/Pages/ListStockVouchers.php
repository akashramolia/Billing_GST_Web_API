<?php

declare(strict_types=1);

namespace App\Filament\App\Resources\StockVouchers\Pages;

use App\Filament\App\Resources\StockVouchers\StockVoucherResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListStockVouchers extends ListRecords
{
    protected static string $resource = StockVoucherResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()];
    }
}
