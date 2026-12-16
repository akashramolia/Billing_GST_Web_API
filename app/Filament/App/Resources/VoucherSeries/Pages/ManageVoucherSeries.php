<?php

declare(strict_types=1);

namespace App\Filament\App\Resources\VoucherSeries\Pages;

use App\Actions\Masters\VoucherSeriesActions;
use App\Filament\App\Resources\VoucherSeries\VoucherSeriesResource;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ManageRecords;

class ManageVoucherSeries extends ManageRecords
{
    protected static string $resource = VoucherSeriesResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()->label('New series')
                ->using(fn (array $data, Action $action) => VoucherSeriesResource::run(
                    $action, fn () => app(VoucherSeriesActions::class)->create($data),
                )),
        ];
    }
}
