<?php

declare(strict_types=1);

namespace App\Filament\App\Resources\GstRates\Pages;

use App\Actions\Masters\GstRateActions;
use App\Filament\App\Resources\GstRates\GstRateResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ManageRecords;

class ManageGstRates extends ManageRecords
{
    protected static string $resource = GstRateResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()->label('New GST rate')->action(function (array $data, CreateAction $action): void {
            GstRateResource::attempt(fn () => app(GstRateActions::class)->save($data), 'GST rate added', $action);
        })];
    }
}
