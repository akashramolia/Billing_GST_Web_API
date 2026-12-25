<?php

declare(strict_types=1);

namespace App\Filament\App\Resources\CreditNotesWithoutStock\Pages;

use App\Filament\App\Resources\CreditNotesWithoutStock\CreditNoteWithoutStockResource;
use App\Filament\App\Support\EditsVoucher;
use Filament\Resources\Pages\EditRecord;

class EditCreditNoteWithoutStock extends EditRecord
{
    use EditsVoucher;

    protected static string $resource = CreditNoteWithoutStockResource::class;
}
