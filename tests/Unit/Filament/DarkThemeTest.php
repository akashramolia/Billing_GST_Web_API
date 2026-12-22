<?php

declare(strict_types=1);

use App\Http\Middleware\ApplyUserTheme;
use App\Models\User;
use App\Support\Ui\Themes;
use Filament\Support\Colors\Color;
use Filament\Support\Facades\FilamentColor;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Akash 22 Dec: "Dark theme means black theme, not blue". Dark backgrounds must be black or neutral grey;
 * the brand blue and orange stay on buttons, links and accents only.
 */
function isNeutralDark(string $hex): bool
{
    [$r, $g, $b] = sscanf(ltrim($hex, '#'), '%02x%02x%02x');

    return max($r, $g, $b) - min($r, $g, $b) <= 6 && max($r, $g, $b) <= 0x30;
}

it('uses black or neutral grey backgrounds for every dark theme', function () {
    foreach (config('billing.themes') as $key => $theme) {
        if (! $theme['dark']) {
            continue;
        }
        expect(isNeutralDark($theme['surface']))->toBeTrue("{$key} surface {$theme['surface']} is not black")
            ->and(isNeutralDark($theme['bar']))->toBeTrue("{$key} bar {$theme['bar']} is not black");
    }
});

it('registers neutral greys, not navy, for a user on the dark theme', function () {
    $request = Request::create('/app');
    $request->setUserResolver(fn () => new User(['theme' => 'aristo_dark']));

    (new ApplyUserTheme)->handle($request, fn () => new Response);

    expect(Themes::keyFor($request->user()))->toBe('aristo_dark')
        ->and(FilamentColor::getColors()['gray'])->toBe(Color::Neutral);
});

it('has no navy backgrounds left in the panel styles', function () {
    foreach (['filament/theme-head.blade.php', 'filament/app/pages/reports.blade.php'] as $view) {
        $css = file_get_contents(resource_path('views/'.$view));
        expect($css)->not->toContain('#0E1A73');
    }
    expect(file_get_contents(resource_path('views/filament/app/pages/reports.blade.php')))
        ->toMatch('/html\.dark \.rpt \{[^}]*--navy: #262626/');
});
