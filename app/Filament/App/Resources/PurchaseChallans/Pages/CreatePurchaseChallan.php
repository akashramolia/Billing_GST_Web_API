<?php

declare(strict_types=1);

namespace App\Filament\App\Resources\PurchaseChallans\Pages;

use App\Filament\App\Resources\PurchaseChallans\PurchaseChallanResource;
use App\Filament\App\Support\CreatesVoucher;
use Filament\Resources\Pages\CreateRecord;

class CreatePurchaseChallan extends CreateRecord
{
    use CreatesVoucher;

    protected static string $resource = PurchaseChallanResource::class;
}
