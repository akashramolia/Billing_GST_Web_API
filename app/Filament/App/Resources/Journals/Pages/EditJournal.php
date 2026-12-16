<?php

declare(strict_types=1);

namespace App\Filament\App\Resources\Journals\Pages;

use App\Filament\App\Resources\Journals\JournalResource;
use App\Filament\App\Support\EditsVoucher;
use Filament\Resources\Pages\EditRecord;

class EditJournal extends EditRecord
{
    use EditsVoucher;

    protected static string $resource = JournalResource::class;
}
