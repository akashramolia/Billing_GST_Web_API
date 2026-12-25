<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\Company;
use App\Models\User;
use App\Support\Tenancy\CurrentCompany;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Resolves {company} for the logged-in account and makes it current (SECURITY §1).
 * Another account's company is a 404, never a 403. A company of the user's own account that the owner has not
 * assigned to them is a 403 with its own code, so the app can go back to the companies they do have (T-276).
 */
final class EnsureCompanyAccess
{
    public function __construct(private readonly CurrentCompany $current) {}

    public function handle(Request $request, Closure $next): Response
    {
        $param = $request->route('company');
        $id = $param instanceof Company ? $param->id : (int) $param;
        $user = $request->user();

        $company = $user instanceof User ? $user->accessibleCompanies()->whereKey($id)->first() : null;
        if ($company === null) {
            abort_unless($user instanceof User && Company::query()->whereKey($id)->where('account_id', $user->account_id ?? 0)->exists(), 404);

            return response()->json(['message' => 'This company is not assigned to you. Ask the owner of the business.', 'code' => 'COMPANY_NOT_ASSIGNED'], 403);
        }

        $this->current->set($company);
        $request->route()?->setParameter('company', $company);

        return $next($request);
    }
}
