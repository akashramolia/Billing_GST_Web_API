<?php

declare(strict_types=1);

namespace App\Filament\App\Resources\Purchases\Pages;

use App\Filament\App\Resources\Purchases\PurchaseResource;
use App\Filament\App\Support\CreatesVoucher;
use Filament\Resources\Pages\CreateRecord;

class CreatePurchase extends CreateRecord
{
    use CreatesVoucher;

    protected static string $resource = PurchaseResource::class;
}
