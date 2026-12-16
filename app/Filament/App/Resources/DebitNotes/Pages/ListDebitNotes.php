<?php

declare(strict_types=1);

namespace App\Filament\App\Resources\DebitNotes\Pages;

use App\Filament\App\Resources\DebitNotes\DebitNoteResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListDebitNotes extends ListRecords
{
    protected static string $resource = DebitNoteResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()];
    }
}
