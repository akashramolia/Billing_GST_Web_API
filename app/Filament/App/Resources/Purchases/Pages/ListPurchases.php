<?php

declare(strict_types=1);

namespace App\Filament\App\Resources\Purchases\Pages;

use App\Filament\App\Resources\Purchases\PurchaseResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListPurchases extends ListRecords
{
    protected static string $resource = PurchaseResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()];
    }
}
