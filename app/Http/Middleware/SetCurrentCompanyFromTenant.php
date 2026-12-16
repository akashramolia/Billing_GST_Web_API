<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\Company;
use App\Support\Tenancy\CurrentCompany;
use Closure;
use Filament\Facades\Filament;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Web panel: the Filament tenant (company) becomes the current company for all scoped queries. */
final class SetCurrentCompanyFromTenant
{
    public function __construct(private readonly CurrentCompany $current) {}

    public function handle(Request $request, Closure $next): Response
    {
        $tenant = Filament::getTenant();
        if ($tenant instanceof Company) {
            $this->current->set($tenant);
        }

        return $next($request);
    }
}
