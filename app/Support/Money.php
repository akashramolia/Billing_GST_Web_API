<?php

declare(strict_types=1);

namespace App\Support;

use Brick\Math\BigDecimal;
use Brick\Math\BigNumber;
use Brick\Math\RoundingMode;

/**
 * Money / quantity helpers. Never use float for money (RULES D1).
 */
final class Money
{
    public static function of(BigNumber|int|string|null $value): BigDecimal
    {
        if ($value === null || $value === '') {
            return BigDecimal::zero();
        }

        return BigDecimal::of($value);
    }

    public static function zero(): BigDecimal
    {
        return BigDecimal::zero();
    }

    /** Round to 2 dp, half-up (RULES D3). */
    public static function round2(BigNumber|int|string|null $value): BigDecimal
    {
        return self::of($value)->toScale(2, RoundingMode::HalfUp);
    }

    public static function round3(BigNumber|int|string|null $value): BigDecimal
    {
        return self::of($value)->toScale(3, RoundingMode::HalfUp);
    }

    public static function round4(BigNumber|int|string|null $value): BigDecimal
    {
        return self::of($value)->toScale(4, RoundingMode::HalfUp);
    }

    /** String with exactly 2 decimals, for JSON / DB. */
    public static function str(BigNumber|int|string|null $value, int $scale = 2): string
    {
        return (string) self::of($value)->toScale($scale, RoundingMode::HalfUp);
    }

    /** @param  iterable<BigNumber|int|string|null>  $values */
    public static function sum(iterable $values): BigDecimal
    {
        $total = BigDecimal::zero();
        foreach ($values as $v) {
            $total = $total->plus(self::of($v));
        }

        return $total;
    }

    /** Indian grouping: 1234567.8 => 12,34,567.80 */
    public static function format(BigNumber|int|string|null $value, int $scale = 2, bool $symbol = false): string
    {
        $d = self::of($value)->toScale($scale, RoundingMode::HalfUp);
        $negative = $d->isNegative();
        $str = (string) $d->abs();
        [$int, $frac] = array_pad(explode('.', $str, 2), 2, '');

        if (strlen($int) > 3) {
            $last3 = substr($int, -3);
            $rest = substr($int, 0, -3);
            $rest = (string) preg_replace('/\B(?=(\d{2})+(?!\d))/', ',', $rest);
            $int = $rest.','.$last3;
        }

        $out = $int.($scale > 0 ? '.'.$frac : '');

        return ($negative ? '-' : '').($symbol ? '₹ ' : '').$out;
    }

    /** "Rupees One Thousand One Hundred Eighty and Fifty Paise Only" (Indian system). */
    public static function inWords(BigNumber|int|string|null $value): string
    {
        $d = self::of($value)->abs()->toScale(2, RoundingMode::HalfUp);
        [$rupees, $paise] = explode('.', (string) $d);
        $rupeeWords = self::numberToWords((int) $rupees);
        $text = 'Rupees '.($rupeeWords === '' ? 'Zero' : $rupeeWords);
        if ((int) $paise > 0) {
            $text .= ' and '.self::numberToWords((int) $paise).' Paise';
        }

        return $text.' Only';
    }

    private static function numberToWords(int $n): string
    {
        if ($n === 0) {
            return '';
        }

        $parts = [];
        foreach ([[10000000, 'Crore'], [100000, 'Lakh'], [1000, 'Thousand'], [100, 'Hundred']] as [$div, $label]) {
            if ($n >= $div) {
                $q = intdiv($n, $div);
                $parts[] = ($div === 10000000 ? self::numberToWords($q) : self::below100($q)).' '.$label;
                $n %= $div;
            }
        }
        if ($n > 0) {
            $parts[] = self::below100($n);
        }

        return implode(' ', $parts);
    }

    private static function below100(int $n): string
    {
        $ones = ['', 'One', 'Two', 'Three', 'Four', 'Five', 'Six', 'Seven', 'Eight', 'Nine', 'Ten', 'Eleven', 'Twelve',
            'Thirteen', 'Fourteen', 'Fifteen', 'Sixteen', 'Seventeen', 'Eighteen', 'Nineteen'];
        $tens = ['', '', 'Twenty', 'Thirty', 'Forty', 'Fifty', 'Sixty', 'Seventy', 'Eighty', 'Ninety'];

        if ($n < 20) {
            return $ones[$n];
        }

        return trim($tens[intdiv($n, 10)].' '.$ones[$n % 10]);
    }
}
