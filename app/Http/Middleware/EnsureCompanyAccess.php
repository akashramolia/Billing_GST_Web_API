<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\Company;
use App\Support\Tenancy\CurrentCompany;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Resolves {company} for the logged-in account and makes it current (SECURITY §1).
 * Another account's company is a 404, never a 403.
 */
final class EnsureCompanyAccess
{
    public function __construct(private readonly CurrentCompany $current) {}

    public function handle(Request $request, Closure $next): Response
    {
        $param = $request->route('company');
        $id = $param instanceof Company ? $param->id : (int) $param;
        $user = $request->user();

        $company = Company::query()->whereKey($id)->where('account_id', $user?->account_id ?? 0)->first();
        abort_if($company === null, 404);

        $this->current->set($company);
        $request->route()?->setParameter('company', $company);

        return $next($request);
    }
}
