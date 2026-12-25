<?php

declare(strict_types=1);

namespace App\Filament\App\Resources\CreditNotesWithoutStock\Pages;

use App\Filament\App\Resources\CreditNotesWithoutStock\CreditNoteWithoutStockResource;
use App\Filament\App\Support\CreatesVoucher;
use Filament\Resources\Pages\CreateRecord;

class CreateCreditNoteWithoutStock extends CreateRecord
{
    use CreatesVoucher;

    protected static string $resource = CreditNoteWithoutStockResource::class;
}
