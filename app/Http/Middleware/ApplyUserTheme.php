<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Support\Ui\Themes;
use Closure;
use Filament\Facades\Filament;
use Filament\Support\Colors\Color;
use Filament\Support\Facades\FilamentColor;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Applies the signed-in user's theme (default Aristo) to the Filament panels. */
final class ApplyUserTheme
{
    public function handle(Request $request, Closure $next): Response
    {
        $theme = Themes::get(Themes::keyFor($request->user()));
        $colors = [
            'primary' => Color::hex($theme['primary']),
            'warning' => Color::hex($theme['accent']),
        ];
        if ($theme['dark']) {
            // Navy-tinted greys so dark mode uses the brand navy base.
            $colors['gray'] = Color::hex('#3B4A8C');
        }
        FilamentColor::register($colors);
        // The theme decides light/dark, so Filament's own switcher is not shown.
        Filament::getCurrentPanel()?->darkMode($theme['dark'], isForced: $theme['dark']);

        return $next($request);
    }
}
