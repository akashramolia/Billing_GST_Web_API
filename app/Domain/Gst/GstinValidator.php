<?php

declare(strict_types=1);

namespace App\Domain\Gst;

/** GSTIN format + checksum + state checks (module 09, RULES C6). */
final class GstinValidator
{
    private const PATTERN = '/^[0-9]{2}[A-Z]{5}[0-9]{4}[A-Z][1-9A-Z]Z[0-9A-Z]$/';

    private const CHARS = '0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZ';

    public static function normalize(?string $gstin): ?string
    {
        if ($gstin === null) {
            return null;
        }
        // Spaces, non-breaking spaces and zero-width characters often come along when a GSTIN is
        // copied from the GST portal or a PDF into Excel; none of them can be part of a GSTIN.
        $g = strtoupper((string) preg_replace('/[\s\x{00A0}\x{200B}-\x{200D}\x{2060}\x{FEFF}]+/u', '', $gstin));

        return $g === '' ? null : $g;
    }

    public static function isValidFormat(string $gstin): bool
    {
        return (bool) preg_match(self::PATTERN, $gstin);
    }

    public static function checksumChar(string $first14): string
    {
        $sum = 0;
        for ($i = 0; $i < 14; $i++) {
            $value = strpos(self::CHARS, $first14[$i]);
            $product = (int) $value * (($i % 2) + 1);
            $sum += intdiv($product, 36) + ($product % 36);
        }

        return self::CHARS[(36 - ($sum % 36)) % 36];
    }

    public static function hasValidChecksum(string $gstin): bool
    {
        return strlen($gstin) === 15 && self::checksumChar(substr($gstin, 0, 14)) === $gstin[14];
    }

    /** @return list<string> error messages (empty = valid) */
    public static function errors(?string $gstin, ?string $stateCode = null): array
    {
        $g = self::normalize($gstin);
        if ($g === null) {
            return [];
        }
        if (! self::isValidFormat($g)) {
            return ['GSTIN format is invalid (15 characters, e.g. 24ABCDE1234F1Z5).'];
        }
        if (! self::hasValidChecksum($g)) {
            return ['GSTIN check digit is invalid. Please re-check the number.'];
        }
        if ($stateCode !== null && substr($g, 0, 2) !== $stateCode) {
            return ['GSTIN starts with '.substr($g, 0, 2)." but the selected state code is {$stateCode}."];
        }

        return [];
    }

    public static function panFrom(string $gstin): string
    {
        return substr(strtoupper($gstin), 2, 10);
    }

    public static function isValidPan(string $pan): bool
    {
        return (bool) preg_match('/^[A-Z]{5}[0-9]{4}[A-Z]$/', strtoupper($pan));
    }
}
