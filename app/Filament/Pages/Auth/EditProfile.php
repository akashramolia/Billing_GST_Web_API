<?php

declare(strict_types=1);

namespace App\Filament\Pages\Auth;

use App\Support\Ui\Themes;
use Filament\Auth\Pages\EditProfile as BaseEditProfile;
use Filament\Forms\Components\Select;
use Filament\Schemas\Schema;

/** Profile page for both panels, with the theme picker (same themes as the app). */
class EditProfile extends BaseEditProfile
{
    public function form(Schema $schema): Schema
    {
        return $schema->components([
            $this->getNameFormComponent(),
            $this->getEmailFormComponent(),
            Select::make('theme')->label('Theme')->options(Themes::options())->required()->native(false)
                ->default(config('billing.default_theme'))->selectablePlaceholder(false),
            $this->getPasswordFormComponent(),
            $this->getPasswordConfirmationFormComponent(),
            $this->getCurrentPasswordFormComponent(),
        ]);
    }

    protected function getRedirectUrl(): ?string
    {
        // Full reload so the new colours apply everywhere.
        return static::getUrl();
    }
}
