<?php

declare(strict_types=1);

namespace App\Domain\Gst\Returns;

use App\Support\Money;
use Brick\Math\BigNumber;

/** The GST portal wants amounts as JSON numbers; they are written digit by digit so no float is ever used (RULES C1). */
final class PortalJson
{
    /** Marks an amount inside the data; encode() writes it as a number. */
    public static function num(BigNumber|int|string|null $value, int $scale = 2): string
    {
        return '#num:'.Money::str($value, $scale).'#';
    }

    /** @param array<mixed> $data */
    public static function encode(array $data): string
    {
        $json = json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

        return (string) preg_replace_callback('/"#num:(-?\d+(?:\.\d+)?)#"/', fn (array $m): string => str_contains($m[1], '.') ? rtrim(rtrim($m[1], '0'), '.') : $m[1], $json);
    }
}
