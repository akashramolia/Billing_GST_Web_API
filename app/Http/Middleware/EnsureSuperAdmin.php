<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Admin API routes only the platform (super) admin may use: plans, app versions, group admins (T-04A). */
final class EnsureSuperAdmin
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if ($user === null || ! $user->isSuperAdmin()) {
            return response()->json(['message' => 'Only the platform admin can do this.', 'code' => 'FORBIDDEN'], 403);
        }

        return $next($request);
    }
}
