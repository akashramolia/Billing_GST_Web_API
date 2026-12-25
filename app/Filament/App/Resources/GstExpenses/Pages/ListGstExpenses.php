<?php

declare(strict_types=1);

namespace App\Filament\App\Resources\GstExpenses\Pages;

use App\Filament\App\Resources\GstExpenses\GstExpenseResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListGstExpenses extends ListRecords
{
    protected static string $resource = GstExpenseResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()];
    }
}
