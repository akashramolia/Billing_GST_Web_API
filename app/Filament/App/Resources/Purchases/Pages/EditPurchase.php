<?php

declare(strict_types=1);

namespace App\Filament\App\Resources\Purchases\Pages;

use App\Filament\App\Resources\Purchases\PurchaseResource;
use App\Filament\App\Support\EditsVoucher;
use Filament\Resources\Pages\EditRecord;

class EditPurchase extends EditRecord
{
    use EditsVoucher;

    protected static string $resource = PurchaseResource::class;
}
