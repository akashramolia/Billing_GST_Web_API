<?php

declare(strict_types=1);

namespace App\Filament\App\Resources\DebitNotesWithoutStock\Pages;

use App\Filament\App\Resources\DebitNotesWithoutStock\DebitNoteWithoutStockResource;
use App\Filament\App\Support\EditsVoucher;
use Filament\Resources\Pages\EditRecord;

class EditDebitNoteWithoutStock extends EditRecord
{
    use EditsVoucher;

    protected static string $resource = DebitNoteWithoutStockResource::class;
}
