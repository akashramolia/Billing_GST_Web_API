<?php

declare(strict_types=1);

namespace App\Filament\Pages\Auth;

use App\Actions\Account\ProfileActions;
use App\Filament\Support\ChangePasswordAction;
use App\Models\AccountMember;
use App\Models\User;
use App\Support\Ui\Themes;
use Filament\Actions\Action;
use Filament\Auth\Pages\EditProfile as BaseEditProfile;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;

/** Profile page for both panels: the app's Profile & account screen, with the theme picker (same themes as the app). */
class EditProfile extends BaseEditProfile
{
    public function form(Schema $schema): Schema
    {
        $isOwner = fn (): bool => $this->profileUser()->hasOwnAccount();

        return $schema->components([
            $this->getNameFormComponent(),
            TextInput::make('business_name')->label('Business name')->required()->maxLength(150)->visible($isOwner)
                ->afterStateHydrated(fn (TextInput $component) => $component->state($this->profileUser()->account?->name)),
            $this->getEmailFormComponent(),
            TextInput::make('mobile')->label('Mobile')->tel()->regex('/^[6-9]\d{9}$/')->unique('users', 'mobile', ignoreRecord: true)
                ->validationMessages(['regex' => 'Enter a 10 digit Indian mobile number.', 'unique' => 'This mobile number is already registered.']),
            Select::make('theme')->label('Theme')->options(Themes::options())->required()->native(false)
                ->default(config('billing.default_theme'))->selectablePlaceholder(false),
            TextEntry::make('works_for')->label('You also work for')->listWithLineBreaks()
                ->visible(fn (): bool => $this->profileUser()->activeMemberships()->isNotEmpty())
                ->state(fn (): array => $this->profileUser()->activeMemberships()->map(fn (AccountMember $m): string => $m->account?->name.' ('.($m->role->name ?? 'no role').')')->all()),
            TextEntry::make('plan')->label('Plan')->visible($isOwner)
                ->state(fn (): string => $this->profileUser()->account->plan->name ?? 'Free'),
            Section::make('Password')->description('Change your password. Forgot it? Log out and use "Forgot password?" on the login page.')
                ->schema([Actions::make([$this->changePasswordAction()])]),
            Section::make('Delete account')->visible($isOwner)->collapsed()
                ->description('Deletes your account and all its companies after 30 days.')
                ->schema([Actions::make([$this->deleteAccountAction()])]),
        ]);
    }

    /** Same as the app's Change password screen (API PUT /auth/password). */
    public function changePasswordAction(): Action
    {
        return ChangePasswordAction::make();
    }

    /** Same as the app's "Delete your account?" (API POST /auth/delete-account). */
    public function deleteAccountAction(): Action
    {
        return Action::make('deleteAccount')->label('Delete my account')->color('danger')->icon('heroicon-o-trash')
            ->requiresConfirmation()
            ->modalHeading('Delete your account?')
            ->modalDescription('All companies, invoices and reports in this account are deleted after 30 days, and you are signed out everywhere now. To cancel, email '.config('billing.support_email').' before then.')
            ->schema([
                TextInput::make('password')->label('Your password')->password()->revealable()->required()->currentPassword(),
            ])
            ->modalSubmitActionLabel('Delete account')
            ->action(function (): void {
                app(ProfileActions::class)->requestDeletion($this->profileUser(), 'web panel');
                Auth::logout();
                session()->invalidate();
                session()->regenerateToken();
                $this->redirect(filament()->getLoginUrl() ?? '/');
            });
    }

    /** @param array<string, mixed> $data */
    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        /** @var User $record */
        $profile = array_intersect_key($data, array_flip(['name', 'mobile', 'theme', 'business_name']));
        app(ProfileActions::class)->update($record, $profile);

        return parent::handleRecordUpdate($record, array_diff_key($data, $profile));
    }

    private function profileUser(): User
    {
        /** @var User $user */
        $user = $this->getUser();

        return $user;
    }

    protected function getRedirectUrl(): ?string
    {
        // Full reload so the new colours apply everywhere.
        return static::getUrl();
    }
}
