<?php

declare(strict_types=1);

namespace App\Http\Controllers\Web;

use App\Domain\Access\Access;
use App\Models\User;
use Filament\Http\Controllers\RedirectToTenantController;
use Filament\Panel;
use Illuminate\Http\RedirectResponse;

/** /billing/app: opens the first company of the user. Only the owner is sent to create one (module 30). */
final class OpenCompanyController extends RedirectToTenantController
{
    protected function redirectToTenantRegistration(Panel $panel): RedirectResponse
    {
        abort_unless(Access::owner(), 403, User::NO_COMPANY);

        return parent::redirectToTenantRegistration($panel);
    }
}
