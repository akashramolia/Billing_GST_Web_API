<?php

declare(strict_types=1);

namespace App\Filament\App\Resources\CreditNotes\Pages;

use App\Filament\App\Resources\CreditNotes\CreditNoteResource;
use App\Filament\App\Support\CreatesVoucher;
use Filament\Resources\Pages\CreateRecord;

class CreateCreditNote extends CreateRecord
{
    use CreatesVoucher;

    protected static string $resource = CreditNoteResource::class;
}
