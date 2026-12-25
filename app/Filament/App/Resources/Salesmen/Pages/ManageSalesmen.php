<?php

declare(strict_types=1);

namespace App\Filament\App\Resources\Salesmen\Pages;

use App\Actions\Masters\SalesmanActions;
use App\Filament\App\Resources\Salesmen\SalesmanResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ManageRecords;

class ManageSalesmen extends ManageRecords
{
    protected static string $resource = SalesmanResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()->using(fn (array $data) => app(SalesmanActions::class)->save($data))];
    }
}
