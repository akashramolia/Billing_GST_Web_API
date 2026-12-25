<?php

declare(strict_types=1);

use App\Support\Tenancy\CurrentCompany;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Route;

/**
 * T-228 (Akash 24 Dec, "do full scan ... like this will not happen again"): opens every page of both panels and
 * fails if any of them shows a raw text key such as "filament-forms::components.select.placeholder".
 * New pages are picked up from the routes, so nothing has to be added here.
 */
function rawTextKeys(string $html): array
{
    // "namespace::group.key" or Laravel's own "validation.required". Blade component names have no dot-separated
    // text key after a known group, so only real text groups are matched for the Filament packages.
    preg_match_all('/\bfilament[a-z-]*::[a-z_\/-]+\.[a-z0-9_.-]+|>\s*(?:validation|passwords|auth|pagination)\.[a-z_]+/', $html, $m);

    return array_values(array_unique($m[0]));
}

/** @return list<string> */
function panelPages(string $panel, array $parameters = []): array
{
    $uris = [];
    foreach (Route::getRoutes() as $route) {
        $name = (string) $route->getName();
        if (! in_array('GET', $route->methods(), true) || ! str_starts_with($name, "filament.{$panel}.")
            || str_contains($name, '.auth.') && str_contains($name, 'verif')) {
            continue;
        }
        $uri = preg_replace('/\{tenant(:\w+)?\}/', $parameters['tenant'] ?? '{tenant}', $route->uri());
        if (! str_contains($uri, '{')) {
            $uris[] = '/'.$uri;
        }
    }

    return array_values(array_unique($uris));
}

it('shows no raw text key on any page', function () {
    $user = $this->makeUser();
    $user->forceFill(['is_platform_admin' => true, 'admin_role' => 'super'])->save();
    // Pages that the admin turns on per subscriber are scanned too (Tally sync, module 24).
    $user->account->update(['tally_sync' => true]);
    $company = $this->makeCompany($user);
    $broken = [];
    $opened = 0;

    foreach (['guest', 'user'] as $who) {
        if ($who === 'user') {
            $this->actingAs($user);
        }
        foreach (['app', 'admin'] as $panel) {
            foreach (panelPages($panel, ['tenant' => $company->slug]) as $uri) {
                Filament::setCurrentPanel($panel);
                app(CurrentCompany::class)->set($company);
                $response = $this->get($uri);
                if ($response->isRedirect() || str_ends_with($uri, '/password-reset/reset')) {
                    continue; // needs a login (or none), or a signed link from an email
                }
                expect($response->status())->toBe(200, "{$who} {$uri}");
                $opened++;
                if ($keys = rawTextKeys((string) $response->getContent())) {
                    $broken["{$who} {$uri}"] = array_slice($keys, 0, 3);
                }
            }
        }
    }

    expect($broken)->toBe([])->and($opened)->toBeGreaterThan(40);
});
