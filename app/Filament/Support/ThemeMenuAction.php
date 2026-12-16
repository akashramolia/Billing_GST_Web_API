<?php

declare(strict_types=1);

namespace App\Filament\Support;

use App\Models\User;
use App\Support\Ui\Themes;
use Filament\Actions\Action;
use Filament\Forms\Components\Radio;
use Filament\Support\Icons\Heroicon;

/** "Theme" item in the user (avatar) menu of both panels: pick and apply a theme in one step. */
final class ThemeMenuAction
{
    public static function make(): Action
    {
        return Action::make('theme')
            ->label('Theme')
            ->icon(Heroicon::OutlinedSwatch)
            ->modalHeading('Choose a theme')
            ->modalDescription('Your choice is saved to your account and also applies in the mobile app.')
            ->modalSubmitActionLabel('Apply')
            ->modalWidth('md')
            ->fillForm(fn (): array => ['theme' => Themes::keyFor(auth()->user())])
            ->schema([
                Radio::make('theme')->hiddenLabel()->required()
                    ->options(Themes::options())
                    ->descriptions(array_map(fn (array $t) => $t['dark'] ? 'Dark' : 'Light', config('billing.themes'))),
            ])
            ->action(function (array $data, $livewire): void {
                $user = auth()->user();
                if ($user instanceof User) {
                    $user->update(['theme' => $data['theme']]);
                }
                // Reload so the new colours apply everywhere.
                $livewire->js('window.location.reload()');
            });
    }
}
