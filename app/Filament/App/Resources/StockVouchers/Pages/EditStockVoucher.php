<?php

declare(strict_types=1);

namespace App\Filament\App\Resources\StockVouchers\Pages;

use App\Filament\App\Resources\StockVouchers\StockVoucherResource;
use App\Filament\App\Support\EditsVoucher;
use Filament\Resources\Pages\EditRecord;

class EditStockVoucher extends EditRecord
{
    use EditsVoucher;

    protected static string $resource = StockVoucherResource::class;
}
