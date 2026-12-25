<?php

declare(strict_types=1);

namespace App\Filament\App\Resources\DeliveryChallans\Pages;

use App\Filament\App\Resources\DeliveryChallans\DeliveryChallanResource;
use App\Filament\App\Support\CreatesVoucher;
use Filament\Resources\Pages\CreateRecord;

class CreateDeliveryChallan extends CreateRecord
{
    use CreatesVoucher;

    protected static string $resource = DeliveryChallanResource::class;
}
