<?php

declare(strict_types=1);

namespace App\Filament\App\Resources\StockVouchers\Pages;

use App\Filament\App\Resources\StockVouchers\StockVoucherResource;
use App\Filament\App\Support\CreatesVoucher;
use Filament\Resources\Pages\CreateRecord;

class CreateStockVoucher extends CreateRecord
{
    use CreatesVoucher;

    protected static string $resource = StockVoucherResource::class;
}
