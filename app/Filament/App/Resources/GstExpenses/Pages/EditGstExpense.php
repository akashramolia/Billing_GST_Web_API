<?php

declare(strict_types=1);

namespace App\Filament\App\Resources\GstExpenses\Pages;

use App\Filament\App\Resources\GstExpenses\GstExpenseResource;
use App\Filament\App\Support\EditsVoucher;
use Filament\Resources\Pages\EditRecord;

class EditGstExpense extends EditRecord
{
    use EditsVoucher;

    protected static string $resource = GstExpenseResource::class;
}
