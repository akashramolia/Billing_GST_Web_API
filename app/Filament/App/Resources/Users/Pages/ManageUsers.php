<?php

declare(strict_types=1);

namespace App\Filament\App\Resources\Users\Pages;

use App\Actions\Account\TeamActions;
use App\Filament\App\Resources\Roles\RoleResource;
use App\Filament\App\Resources\Users\UserResource;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ManageRecords;
use Filament\Support\Icons\Heroicon;

class ManageUsers extends ManageRecords
{
    protected static string $resource = UserResource::class;

    protected ?string $subheading = 'People who log in to your account with their own email. They open only the companies you assign, and their role decides which screens they see and what they may do.';

    protected function getHeaderActions(): array
    {
        return [
            Action::make('roles')->label('Roles')->icon(Heroicon::OutlinedShieldCheck)->color('gray')->url(fn (): string => RoleResource::getUrl()),
            CreateAction::make()->label('Add user')->modalHeading('Add user')->modalSubmitActionLabel('Add user')->createAnother(false)
                ->action(fn (array $data, CreateAction $action) => UserResource::attempt(
                    fn () => app(TeamActions::class)->addUser(UserResource::owner(), $data),
                    empty($data['password']) ? 'User added. We emailed them a link to set their password.' : 'User added', $action,
                )),
        ];
    }
}
