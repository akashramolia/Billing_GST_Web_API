<?php

declare(strict_types=1);

namespace App\Filament\App\Resources\DeliveryChallans\Pages;

use App\Filament\App\Resources\DeliveryChallans\DeliveryChallanResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListDeliveryChallans extends ListRecords
{
    protected static string $resource = DeliveryChallanResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()];
    }
}
