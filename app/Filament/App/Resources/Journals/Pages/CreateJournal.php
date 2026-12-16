<?php

declare(strict_types=1);

namespace App\Filament\App\Resources\Journals\Pages;

use App\Filament\App\Resources\Journals\JournalResource;
use App\Filament\App\Support\CreatesVoucher;
use Filament\Resources\Pages\CreateRecord;

class CreateJournal extends CreateRecord
{
    use CreatesVoucher;

    protected static string $resource = JournalResource::class;
}
