<?php

declare(strict_types=1);

namespace App\Filament\App\Pages\Tenancy;

use App\Actions\Masters\CompanyActions;
use App\Domain\Access\Access;
use App\Filament\App\Support\CompanyFields;
use App\Filament\Concerns\RunsDomainActions;
use Filament\Pages\Tenancy\RegisterTenant;
use Filament\Schemas\Schema;
use Illuminate\Database\Eloquent\Model;

class RegisterCompany extends RegisterTenant
{
    use RunsDomainActions;

    /** Only the owner adds companies. */
    public static function canView(): bool
    {
        return parent::canView() && Access::owner();
    }

    public static function getLabel(): string
    {
        return 'Create company';
    }

    public function form(Schema $schema): Schema
    {
        return $schema->components(CompanyFields::details(creating: true));
    }

    protected function handleRegistration(array $data): Model
    {
        return $this->domain(fn () => app(CompanyActions::class)->create(auth()->user()->account, $data));
    }
}
