<?php

declare(strict_types=1);

namespace App\Domain\Gst\Returns;

use App\Models\State;

/** "24-Gujarat" from a GST state code, the way the portal writes a place of supply. */
final class GstStates
{
    /** @var array<string, string>|null */
    private static ?array $names = null;

    public static function label(string $code): string
    {
        $code = str_pad($code, 2, '0', STR_PAD_LEFT);
        self::$names ??= State::query()->pluck('name', 'gst_code')->all();

        return $code.(isset(self::$names[$code]) ? '-'.self::$names[$code] : '');
    }
}
