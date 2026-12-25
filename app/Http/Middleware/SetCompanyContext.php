<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\User;
use App\Support\Tenancy\CurrentCompany;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** API routes outside a company that still depend on the subscriber (its plan, the user's role): ?company_id= names the open company. */
final class SetCompanyContext
{
    public function __construct(private readonly CurrentCompany $current) {}

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if ($user instanceof User && $request->integer('company_id') > 0) {
            $this->current->set($user->accessibleCompanies()->find($request->integer('company_id')));
        }

        return $next($request);
    }
}
