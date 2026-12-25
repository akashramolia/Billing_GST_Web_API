<?php

declare(strict_types=1);

namespace App\Http\Responses;

use Filament\Auth\Http\Responses\LoginResponse as FilamentLoginResponse;
use Filament\Facades\Filament;
use Illuminate\Http\RedirectResponse;
use Livewire\Features\SupportRedirects\Redirector;

/** After login the company panel opens the list of companies (OpenCompanyController), not the first one. */
final class LoginResponse extends FilamentLoginResponse
{
    public function toResponse($request): RedirectResponse|Redirector
    {
        return Filament::getCurrentOrDefaultPanel()?->getId() === 'app' ? redirect()->intended(url('app')) : parent::toResponse($request);
    }
}
