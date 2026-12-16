<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Domain\Saas\SubscriberAdmin;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** /admin API routes: platform admins only, and never through an impersonation token (T-049). */
final class EnsurePlatformAdmin
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        $tokenName = $user?->currentAccessToken()?->name;
        if ($user === null || ! $user->is_platform_admin || SubscriberAdmin::impersonatorFromTokenName($tokenName) !== null) {
            return response()->json(['message' => 'Platform admins only.', 'code' => 'FORBIDDEN'], 403);
        }

        return $next($request);
    }
}
