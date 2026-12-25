<?php

declare(strict_types=1);

namespace App\Filament\App\Resources\CreditNotesWithoutStock\Pages;

use App\Filament\App\Resources\CreditNotesWithoutStock\CreditNoteWithoutStockResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListCreditNotesWithoutStock extends ListRecords
{
    protected static string $resource = CreditNoteWithoutStockResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()];
    }
}
