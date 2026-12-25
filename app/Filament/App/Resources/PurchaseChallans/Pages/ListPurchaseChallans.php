<?php

declare(strict_types=1);

namespace App\Filament\App\Resources\PurchaseChallans\Pages;

use App\Filament\App\Resources\PurchaseChallans\PurchaseChallanResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListPurchaseChallans extends ListRecords
{
    protected static string $resource = PurchaseChallanResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()];
    }
}
