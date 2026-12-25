<?php

declare(strict_types=1);

namespace App\Filament\App\Pages;

use App\Actions\Gst\PortalLoginActions;
use App\Filament\App\Support\LimitedPage;
use App\Filament\Support\Records;
use App\Models\PortalLogin;
use App\Models\User;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use UnitEnum;

/** Tools & utilities → E-way bill login: user name and password for the portal (module 28). */
class EwayBillLogin extends Page
{
    use LimitedPage;

    /** A key of PortalLogin::SERVICES. */
    protected const SERVICE = 'eway';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedKey;

    protected static string|UnitEnum|null $navigationGroup = 'Tools & utilities';

    protected static ?string $navigationLabel = 'E-way bill login';

    protected static ?int $navigationSort = 4;

    protected static ?string $title = 'E-way bill login';

    protected static ?string $slug = 'eway-bill-login';

    protected string $view = 'filament.app.pages.portal-login';

    public static function roleNeeds(): string
    {
        return 'company.use';
    }

    public static function planFeature(): string
    {
        return static::SERVICE === 'einvoice' ? 'e_invoice' : 'eway_bill';
    }

    public function login(): ?PortalLogin
    {
        return PortalLogin::query()->where('service', static::SERVICE)->first();
    }

    public function hint(): string
    {
        return 'The API user name and password made on the '.strtolower(PortalLogin::SERVICES[static::SERVICE]).' portal. They are kept for the direct connection to the portal, which is not switched on yet. Until then use the file on the Generate page.';
    }

    public function saveLoginAction(): Action
    {
        return Action::make('saveLogin')->label(fn (): string => $this->login() === null ? 'Enter login details' : 'Change')->icon(Heroicon::OutlinedPencilSquare)
            ->modalHeading(PortalLogin::SERVICES[static::SERVICE].' login details')->modalSubmitActionLabel('Save')
            ->fillForm(fn (): array => ['username' => $this->login()?->username])
            ->schema(fn (): array => [
                TextInput::make('username')->label('User name')->required()->maxLength(100)->autocomplete(false),
                TextInput::make('password')->label('Password')->password()->revealable()->required()->maxLength(200)->autocomplete('new-password'),
            ])
            ->action(function (array $data, PortalLoginActions $actions): void {
                $actions->save(static::SERVICE, $data['username'], $data['password'], Records::as(auth()->user(), User::class));
                Notification::make()->success()->title('Login details saved')->send();
            });
    }

    public function removeLoginAction(): Action
    {
        return Action::make('removeLogin')->label('Remove')->icon(Heroicon::OutlinedTrash)->color('danger')->outlined()->requiresConfirmation()
            ->action(function (PortalLoginActions $actions): void {
                $actions->remove(static::SERVICE);
                Notification::make()->success()->title('Login details removed')->send();
            });
    }
}
