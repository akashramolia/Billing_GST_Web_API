<?php

declare(strict_types=1);

namespace App\Filament\App\Pages\Auth;

use App\Domain\Saas\AccountProvisioner;
use Filament\Auth\Pages\Register as BaseRegister;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Schema;
use Illuminate\Database\Eloquent\Model;
use SensitiveParameter;

/** Sign-up creates the SaaS account (free plan) + owner user (module 01). */
class Register extends BaseRegister
{
    public function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('name')->label('Your name')->required()->maxLength(255)->autofocus(),
            TextInput::make('business_name')->label('Business name')->required()->maxLength(150),
            $this->getEmailFormComponent(),
            TextInput::make('mobile')->label('Mobile')->tel()->required()->regex('/^[6-9]\d{9}$/')->maxLength(10)
                ->unique('users', 'mobile')
                ->validationMessages(['regex' => 'Enter a 10 digit Indian mobile number.', 'unique' => 'This mobile number is already registered.']),
            $this->getPasswordFormComponent(),
            $this->getPasswordConfirmationFormComponent(),
        ]);
    }

    protected function handleRegistration(#[SensitiveParameter] array $data): Model
    {
        return app(AccountProvisioner::class)->register($data);
    }
}
