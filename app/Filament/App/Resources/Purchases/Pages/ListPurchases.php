<?php

declare(strict_types=1);

namespace App\Filament\App\Resources\Purchases\Pages;

use App\Filament\App\Pages\PurchaseFromPdf;
use App\Filament\App\Resources\Purchases\PurchaseResource;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;
use Filament\Support\Icons\Heroicon;

class ListPurchases extends ListRecords
{
    protected static string $resource = PurchaseResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('fromPdf')->label('Add from PDF')->visible(fn (): bool => PurchaseFromPdf::canAccess())->icon(Heroicon::OutlinedDocumentArrowUp)->color('gray')->url(fn (): string => PurchaseFromPdf::getUrl()),
            CreateAction::make(),
        ];
    }
}
