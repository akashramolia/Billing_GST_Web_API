<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class EnsureAccountActive
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if ($user !== null && ($user->account?->isSuspended() || $user->account?->deletion_requested_at !== null)) {
            $user->currentAccessToken()?->delete();

            return response()->json(['message' => 'Account suspended or scheduled for deletion. Contact support.', 'code' => 'ACCOUNT_SUSPENDED'], 403);
        }
        // Turned off or removed by the owner (module 30).
        if ($user !== null && $user->account_id !== null && ! $user->isActiveMember()) {
            $user->currentAccessToken()?->delete();

            return response()->json(['message' => User::TURNED_OFF, 'code' => 'USER_INACTIVE'], 401);
        }
        if ($user !== null && $user->email_verified_at === null && ! $request->routeIs('api.auth.*')) {
            return response()->json(['message' => 'Please verify your email address first.', 'code' => 'EMAIL_NOT_VERIFIED'], 403);
        }

        return $next($request);
    }
}
