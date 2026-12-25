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
 * A company the user may not open is a 404, never a 403, whether it is there or not. The code tells the app to
 * go back to the companies they do have, as the owner may have just taken this one away (module 30).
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
            return response()->json(['message' => 'This company is not available to you.', 'code' => 'COMPANY_NOT_FOUND'], 404);
        }

        $this->current->set($company);
        $request->route()?->setParameter('company', $company);

        return $next($request);
    }
}
