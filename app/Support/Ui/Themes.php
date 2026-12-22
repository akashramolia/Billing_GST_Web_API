<?php

declare(strict_types=1);

namespace App\Support\Ui;

use App\Models\User;

/** UI themes shared by the web panels and the Flutter app (config billing.themes). */
final class Themes
{
    /** @return array<string, string> key => label */
    public static function options(): array
    {
        return array_map(fn (array $t) => $t['label'], config('billing.themes'));
    }

    /** @return list<string> */
    public static function keys(): array
    {
        return array_keys(config('billing.themes'));
    }

    public static function keyFor(?User $user): string
    {
        $key = $user?->theme;

        return is_string($key) && array_key_exists($key, config('billing.themes')) ? $key : config('billing.default_theme');
    }

    /** @return array{label: string, primary: string, accent: string, surface: string, bar: string, dark: bool} */
    public static function get(string $key): array
    {
        return config('billing.themes.'.$key) ?? config('billing.themes.'.config('billing.default_theme'));
    }
}
