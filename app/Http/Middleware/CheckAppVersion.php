<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\AppVersion;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Force update (T-123): a request from an app version marked "update required" gets
 * 426 UPDATE_REQUIRED. Requests without X-App-Platform/X-App-Version are not checked,
 * nor are the version check itself and the admin API (so an admin can always unmark).
 */
final class CheckAppVersion
{
    public function handle(Request $request, Closure $next): Response
    {
        $platform = strtolower((string) $request->header('X-App-Platform', ''));
        $version = (string) $request->header('X-App-Version', '');

        if ($platform === '' || $version === '' || ! array_key_exists($platform, AppVersion::PLATFORMS)
            || $request->is('api/v1/admin/*', 'api/v1/app/version-check')) {
            return $next($request);
        }

        $check = AppVersion::check($platform, $version);
        if ($check['update_required']) {
            return response()->json([
                'message' => $check['message'],
                'code' => 'UPDATE_REQUIRED',
                'store_url' => $check['store_url'],
                'latest_version' => $check['latest_version'],
            ], 426);
        }

        return $next($request);
    }
}
