<?php

declare(strict_types=1);

namespace App\Filament\App\Resources\GstExpenses\Pages;

use App\Filament\App\Resources\GstExpenses\GstExpenseResource;
use App\Filament\App\Support\CreatesVoucher;
use Filament\Resources\Pages\CreateRecord;

class CreateGstExpense extends CreateRecord
{
    use CreatesVoucher;

    protected static string $resource = GstExpenseResource::class;
}
