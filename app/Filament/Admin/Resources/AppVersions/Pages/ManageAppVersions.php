<?php

declare(strict_types=1);

namespace App\Filament\Admin\Resources\AppVersions\Pages;

use App\Filament\Admin\Resources\AppVersions\AppVersionResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ManageRecords;

class ManageAppVersions extends ManageRecords
{
    protected static string $resource = AppVersionResource::class;

    protected ?string $subheading = 'Mark an app version as "Update required" to stop it from using the app until the user updates from the store.';

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()->label('Add version')];
    }
}
