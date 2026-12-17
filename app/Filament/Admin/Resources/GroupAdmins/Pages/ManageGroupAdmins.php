<?php

declare(strict_types=1);

namespace App\Filament\Admin\Resources\GroupAdmins\Pages;

use App\Domain\Saas\SubscriberAdmin;
use App\Filament\Admin\Resources\GroupAdmins\GroupAdminResource;
use App\Filament\Support\Records;
use App\Models\User;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ManageRecords;

class ManageGroupAdmins extends ManageRecords
{
    protected static string $resource = GroupAdminResource::class;

    protected ?string $subheading = 'Group admins log in to this admin panel and the app, add their own subscribers and manage or impersonate only those.';

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()->label('Add group admin')
                ->using(fn (array $data) => app(SubscriberAdmin::class)->createGroupAdmin(Records::as(auth()->user(), User::class), $data)),
        ];
    }
}
