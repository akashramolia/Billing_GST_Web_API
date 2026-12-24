<?php

declare(strict_types=1);

namespace App\Filament\Support;

use App\Actions\Account\PasswordActions;
use App\Models\User;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Illuminate\Validation\Rules\Password;

/**
 * "Change password" in the user (avatar) menu and on the profile page of both panels (module 01).
 * Same rules as the app (PUT /auth/password): current password, new password min 8, confirm.
 * Signs out the mobile app on every device and emails the owner.
 */
final class ChangePasswordAction
{
    public static function make(string $name = 'changePassword'): Action
    {
        return Action::make($name)
            ->label('Change password')
            ->icon(Heroicon::OutlinedKey)
            ->modalHeading('Change password')
            ->modalDescription('You stay signed in here. The mobile app is signed out on every device and you get a confirmation email. Forgot it? Log out and use "Forgot password?" on the login page.')
            ->modalSubmitActionLabel('Change password')
            ->modalWidth('md')
            // Keep this a closure. The panel providers call make() while the app is still booting; building the
            // fields then loads Filament's form texts before they are registered, and every dropdown and
            // button shows its raw key ("filament-forms::components.select.placeholder").
            ->schema(fn (): array => [
                TextInput::make('current_password')->label('Current password')->password()->revealable()->required()->currentPassword(),
                TextInput::make('password')->label('New password')->password()->revealable()->required()
                    ->rule(Password::min(8))->different('current_password')->same('password_confirmation')
                    ->validationMessages(['different' => 'The new password must be different from the current one.', 'same' => 'The passwords do not match.']),
                TextInput::make('password_confirmation')->label('Confirm new password')->password()->revealable()->required(),
            ])
            ->action(function (array $data): void {
                $user = Filament::auth()->user();
                if (! $user instanceof User) {
                    return;
                }
                app(PasswordActions::class)->change($user, (string) $data['password'], 'web');
                // Keep this browser signed in after the hash changes (AuthenticateSession checks it).
                if (request()->hasSession()) {
                    request()->session()->put('password_hash_'.Filament::getAuthGuard(), $user->getAuthPassword());
                }
                Notification::make()->success()->title('Password changed')->body('Use the new password next time you log in.')->send();
            });
    }
}
