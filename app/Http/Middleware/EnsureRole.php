<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Domain\Access\Access;
use App\Domain\Access\ApiPermissions;
use App\Domain\Exceptions\DomainException;
use App\Domain\Saas\Features;
use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * API side of users and roles (module 30). `role:backup.use` names the permission; plain `role`, on every
 * company route, looks it up in ApiPermissions. A route that is not listed there is for the owner only.
 * A feature that is not in the account's plan (module 32) is refused here too.
 */
final class EnsureRole
{
    public function handle(Request $request, Closure $next, ?string $permission = null): Response
    {
        $user = $request->user();
        if (! $user instanceof User || ! $user->allows($permission ?? ApiPermissions::of($request))) {
            return response()->json(['message' => "Your role doesn't allow this. Ask the owner of the business.", 'code' => 'ROLE_FORBIDDEN'], 403);
        }

        if (! Access::has(Features::ofRequest($request))) {
            return response()->json(['message' => DomainException::NOT_AVAILABLE, 'code' => 'NOT_AVAILABLE'], 403);
        }

        return $next($request);
    }
}
