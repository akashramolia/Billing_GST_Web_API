<?php

declare(strict_types=1);

namespace App\Domain\WhatsApp;

/** Indian mobile numbers as WhatsApp wants them (91 and ten digits) and as ledgers keep them (ten digits). */
final class Phone
{
    /** 91XXXXXXXXXX, or null when it is not an Indian mobile number. */
    public static function wa(?string $number): ?string
    {
        $digits = (string) preg_replace('/\D/', '', (string) $number);
        if (strlen($digits) === 12 && str_starts_with($digits, '91')) {
            $digits = substr($digits, 2);
        } elseif (strlen($digits) === 11 && str_starts_with($digits, '0')) {
            $digits = substr($digits, 1);
        }

        return preg_match('/^[6-9]\d{9}$/', $digits) === 1 ? '91'.$digits : null;
    }

    /** The ten digits a ledger keeps, or null for a number from outside India. */
    public static function local(string $waId): ?string
    {
        $wa = self::wa($waId);

        return $wa === null ? null : substr($wa, 2);
    }

    /** 98xxxxxx10: enough to recognise a number on a screen or in a log. */
    public static function masked(string $number): string
    {
        $digits = (string) preg_replace('/\D/', '', $number);

        return strlen($digits) < 6 ? $digits : substr($digits, 0, 4).str_repeat('x', strlen($digits) - 6).substr($digits, -2);
    }
}
