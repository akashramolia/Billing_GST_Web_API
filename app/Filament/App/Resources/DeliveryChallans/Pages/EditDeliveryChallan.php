<?php

declare(strict_types=1);

namespace App\Filament\App\Resources\DeliveryChallans\Pages;

use App\Filament\App\Resources\DeliveryChallans\DeliveryChallanResource;
use App\Filament\App\Support\EditsVoucher;
use Filament\Resources\Pages\EditRecord;

class EditDeliveryChallan extends EditRecord
{
    use EditsVoucher;

    protected static string $resource = DeliveryChallanResource::class;
}
