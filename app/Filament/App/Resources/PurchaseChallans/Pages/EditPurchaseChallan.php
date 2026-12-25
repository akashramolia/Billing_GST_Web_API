<?php

declare(strict_types=1);

namespace App\Filament\App\Resources\PurchaseChallans\Pages;

use App\Filament\App\Resources\PurchaseChallans\PurchaseChallanResource;
use App\Filament\App\Support\EditsVoucher;
use Filament\Resources\Pages\EditRecord;

class EditPurchaseChallan extends EditRecord
{
    use EditsVoucher;

    protected static string $resource = PurchaseChallanResource::class;
}
