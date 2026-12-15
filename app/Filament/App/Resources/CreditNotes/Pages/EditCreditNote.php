<?php

declare(strict_types=1);

namespace App\Filament\App\Resources\CreditNotes\Pages;

use App\Filament\App\Resources\CreditNotes\CreditNoteResource;
use App\Filament\App\Support\EditsVoucher;
use Filament\Resources\Pages\EditRecord;

class EditCreditNote extends EditRecord
{
    use EditsVoucher;

    protected static string $resource = CreditNoteResource::class;
}
