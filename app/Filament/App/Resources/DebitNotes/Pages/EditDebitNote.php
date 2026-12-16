<?php

declare(strict_types=1);

namespace App\Filament\App\Resources\DebitNotes\Pages;

use App\Filament\App\Resources\DebitNotes\DebitNoteResource;
use App\Filament\App\Support\EditsVoucher;
use Filament\Resources\Pages\EditRecord;

class EditDebitNote extends EditRecord
{
    use EditsVoucher;

    protected static string $resource = DebitNoteResource::class;
}
