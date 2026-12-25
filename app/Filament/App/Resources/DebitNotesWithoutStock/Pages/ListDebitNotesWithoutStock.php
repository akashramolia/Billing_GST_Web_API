<?php

declare(strict_types=1);

namespace App\Filament\App\Resources\DebitNotesWithoutStock\Pages;

use App\Filament\App\Resources\DebitNotesWithoutStock\DebitNoteWithoutStockResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListDebitNotesWithoutStock extends ListRecords
{
    protected static string $resource = DebitNoteWithoutStockResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()];
    }
}
