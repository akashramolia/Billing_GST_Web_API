<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Domain\Access\Access;
use App\Domain\Access\PanelPages;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Web side of users and roles (module 30): a page nobody has given a permission is for the owner only.
 * The pages check the permission itself (LimitedPage, LimitedResource); this also runs on every Livewire request.
 */
final class EnsurePanelRole
{
    public function handle(Request $request, Closure $next): Response
    {
        $page = $request->route()?->getAction('uses');
        if (is_string($page) && ! PanelPages::decided(explode('@', $page)[0])) {
            abort_unless(Access::owner(), 403);
        }

        return $next($request);
    }
}
