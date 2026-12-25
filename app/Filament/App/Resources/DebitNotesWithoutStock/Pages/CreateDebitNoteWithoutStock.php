<?php

declare(strict_types=1);

namespace App\Filament\App\Resources\DebitNotesWithoutStock\Pages;

use App\Filament\App\Resources\DebitNotesWithoutStock\DebitNoteWithoutStockResource;
use App\Filament\App\Support\CreatesVoucher;
use Filament\Resources\Pages\CreateRecord;

class CreateDebitNoteWithoutStock extends CreateRecord
{
    use CreatesVoucher;

    protected static string $resource = DebitNoteWithoutStockResource::class;
}
