<?php

declare(strict_types=1);

namespace App\Filament\App\Resources\DebitNotes\Pages;

use App\Filament\App\Resources\DebitNotes\DebitNoteResource;
use App\Filament\App\Support\CreatesVoucher;
use Filament\Resources\Pages\CreateRecord;

class CreateDebitNote extends CreateRecord
{
    use CreatesVoucher;

    protected static string $resource = DebitNoteResource::class;
}
