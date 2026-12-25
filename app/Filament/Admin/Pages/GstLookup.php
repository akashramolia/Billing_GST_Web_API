<?php

declare(strict_types=1);

namespace App\Filament\Admin\Pages;

use App\Domain\Exceptions\DomainException;
use App\Domain\Gst\Lookup\GstinLookup;
use App\Domain\Gst\Lookup\GstinProvider;
use App\Models\PlatformSetting;
use App\Models\User;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;

/** GST lookup settings (T-222): which service fills business details from a GSTIN, and its API key. */
class GstLookup extends Page
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedMagnifyingGlass;

    protected static ?string $navigationLabel = 'GST lookup';

    protected static ?string $title = 'GST lookup';

    protected static ?string $slug = 'gst-lookup';

    protected static ?int $navigationSort = 50;

    protected string $view = 'filament.admin.pages.gst-lookup';

    /** Platform (super) admin only; group admins don't see it (T-04A). */
    public static function canAccess(): bool
    {
        $u = auth()->user();

        return $u instanceof User && $u->isSuperAdmin();
    }

    /** @return array<string, mixed> */
    protected function getViewData(): array
    {
        $lookup = app(GstinLookup::class);
        $key = PlatformSetting::read(GstinLookup::API_KEY);

        return [
            'provider' => $lookup->provider(),
            'isOn' => $lookup->isOn(),
            'keyHint' => $key === null ? null : '••••'.(strlen($key) > 8 ? substr($key, -4) : ''),
        ];
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('toggle')->label(fn (): string => app(GstinLookup::class)->isOn() ? 'Turn off' : 'Turn on')
                ->icon(Heroicon::OutlinedPower)->color(fn (): string => app(GstinLookup::class)->isOn() ? 'danger' : 'success')
                ->visible(fn (): bool => app(GstinLookup::class)->hasKey())
                ->requiresConfirmation()
                ->modalHeading(fn (): string => app(GstinLookup::class)->isOn() ? 'Turn off GST lookup' : 'Turn on GST lookup')
                ->modalDescription(fn (): string => app(GstinLookup::class)->isOn()
                    ? 'The Fetch details button disappears from the web forms and the app for every subscriber. The API key stays saved.'
                    : 'The Fetch details button comes back on the web forms and in the app, except for subscribers you turned off.')
                ->action(function (): void {
                    $lookup = app(GstinLookup::class);
                    $on = ! $lookup->isOn();
                    PlatformSetting::store(GstinLookup::ENABLED, $on ? '1' : '0');
                    $this->audit($on ? 'GST lookup turned on' : 'GST lookup turned off', $lookup->provider()->value);
                    Notification::make()->success()->title('GST lookup turned '.($on ? 'on' : 'off'))->send();
                }),
            Action::make('test')->label('Test with a GSTIN')->icon(Heroicon::OutlinedPlay)->color('gray')
                ->visible(fn (): bool => app(GstinLookup::class)->hasKey())
                ->schema([TextInput::make('gstin')->label('GSTIN')->required()->maxLength(20)->helperText('Any real GST number, for example your own.')])
                ->modalSubmitActionLabel('Test')
                ->action(function (array $data): void {
                    /** @var User $user */
                    $user = auth()->user();
                    try {
                        $d = app(GstinLookup::class)->fetch($data['gstin'], $user);
                    } catch (DomainException $e) {
                        Notification::make()->danger()->persistent()->title('Lookup failed')->body($e->getMessage())->send();

                        return;
                    }
                    Notification::make()->success()->persistent()->title('It works: '.$d['name'])
                        ->body(e(implode(', ', array_filter([$d['address'], $d['city'], $d['pincode'], $d['status']]))))->send();
                }),
            Action::make('configure')->label(fn (): string => app(GstinLookup::class)->hasKey() ? 'Change service or key' : 'Add API key')
                ->icon(Heroicon::OutlinedKey)
                ->fillForm(fn (): array => ['provider' => app(GstinLookup::class)->provider()->value])
                ->schema([
                    Select::make('provider')->label('Service')->options(GstinProvider::options())->required()->selectablePlaceholder(false),
                    TextInput::make('api_key')->label('API key')->password()->revealable()->required()->maxLength(500)
                        ->autocomplete('new-password')->helperText('Stored encrypted. It is never shown again after saving.'),
                ])
                ->action(function (array $data): void {
                    PlatformSetting::store(GstinLookup::PROVIDER, $data['provider']);
                    PlatformSetting::store(GstinLookup::API_KEY, trim((string) $data['api_key']));
                    $this->audit('GST lookup key saved', $data['provider']);
                    Notification::make()->success()->title('Saved')->body('Use "Test with a GSTIN" to check that it works.')->send();
                }),
            Action::make('remove')->label('Remove key')->icon(Heroicon::OutlinedTrash)->color('danger')->requiresConfirmation()
                ->modalDescription('The Fetch details button will disappear from the web forms and the app until a key is added again.')
                ->visible(fn (): bool => app(GstinLookup::class)->hasKey())
                ->action(function (): void {
                    PlatformSetting::store(GstinLookup::API_KEY, null);
                    $this->audit('GST lookup key removed', app(GstinLookup::class)->provider()->value);
                    Notification::make()->success()->title('Key removed')->send();
                }),
        ];
    }

    private function audit(string $what, string $provider): void
    {
        /** @var User $user */
        $user = auth()->user();
        activity('admin')->causedBy($user)->withProperties(['provider' => $provider])->log($what);
    }
}
