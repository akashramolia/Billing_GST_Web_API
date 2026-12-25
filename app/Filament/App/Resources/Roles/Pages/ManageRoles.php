<?php

declare(strict_types=1);

namespace App\Filament\App\Resources\Roles\Pages;

use App\Actions\Account\TeamActions;
use App\Filament\App\Resources\Roles\RoleResource;
use App\Filament\App\Resources\Users\UserResource;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ManageRecords;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;

class ManageRoles extends ManageRecords
{
    protected static string $resource = RoleResource::class;

    protected ?string $subheading = 'A role is a list of what its users may see and do. A change works at once for everyone who has the role. Users, roles, new companies and unlocking stay with the owner.';

    protected function getHeaderActions(): array
    {
        return [
            Action::make('users')->label('Users')->icon(Heroicon::OutlinedUsers)->color('gray')->url(fn (): string => UserResource::getUrl()),
            CreateAction::make()->label('New role')->modalSubmitActionLabel('Add role')->createAnother(false)->modalWidth(Width::FiveExtraLarge)
                ->action(fn (array $data, CreateAction $action) => UserResource::attempt(fn () => app(TeamActions::class)->saveRole(UserResource::owner(), $data), 'Role added', $action)),
        ];
    }
}
