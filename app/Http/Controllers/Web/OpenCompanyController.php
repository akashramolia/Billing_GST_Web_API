<?php

declare(strict_types=1);

namespace App\Http\Controllers\Web;

use App\Domain\Access\Access;
use App\Models\Company;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;

/**
 * /billing/app, where every login lands (T-279): a list of companies to choose from, or straight into the company
 * when there is only one. Only an owner is sent to create the first (module 30). Bound in place of Filament's
 * RedirectToTenantController, which always opens the first company.
 */
final class OpenCompanyController
{
    public function __invoke(): RedirectResponse|View
    {
        /** @var User $user */
        $user = Filament::auth()->user();
        $panel = Filament::getCurrentOrDefaultPanel();
        $companies = $user->accessibleCompanies()->with(['account', 'state'])->orderBy('name')->get();

        if ($companies->isEmpty()) {
            abort_unless(Access::owner(), 403, User::NO_COMPANY);

            return redirect((string) $panel->getTenantRegistrationUrl());
        }
        if ($companies->count() === 1) {
            return redirect((string) $panel->getUrl($companies->first()));
        }

        return view('choose-company', [
            'user' => $user,
            // The user's own business first.
            'groups' => $companies->sortBy(fn (Company $c): array => [$c->account_id !== $user->account_id, $c->account?->name, $c->name])
                ->groupBy('account_id'),
            'url' => fn (Company $c): string => (string) $panel->getUrl($c),
        ]);
    }
}
