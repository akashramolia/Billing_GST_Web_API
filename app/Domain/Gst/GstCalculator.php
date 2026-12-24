<?php

declare(strict_types=1);

namespace App\Domain\Gst;

use App\Support\Money;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

/**
 * Exact calculation order from docs/modules/09-gst-engine.md. Server is authoritative.
 */
final class GstCalculator
{
    public function line(LineInput $in, bool $interstate): LineResult
    {
        $qty = Money::of($in->qty);
        $gstRate = Money::of($in->gstRate);
        $rate = Money::of($in->rate);

        if ($in->rateIncludesTax && ! $gstRate->isZero()) {
            $rate = $rate->multipliedBy(100)->dividedBy($gstRate->plus(100), 4, RoundingMode::HalfUp);
        }

        $gross = $qty->multipliedBy($rate);
        $discount = Money::round2($gross->multipliedBy(Money::of($in->discountPct))->dividedBy(100, 10, RoundingMode::HalfUp));
        $taxable = Money::round2($gross->minus($discount));

        if ($interstate) {
            $igst = Money::round2($taxable->multipliedBy($gstRate)->dividedBy(100, 10, RoundingMode::HalfUp));
            $cgst = $sgst = BigDecimal::zero()->toScale(2);
        } else {
            $half = $taxable->multipliedBy($gstRate)->dividedBy(200, 10, RoundingMode::HalfUp);
            $cgst = $sgst = Money::round2($half);
            $igst = BigDecimal::zero()->toScale(2);
        }

        return new LineResult(
            rate: Money::round4($rate),
            gross: Money::round2($gross),
            discountAmount: $discount,
            taxable: $taxable,
            cgst: $cgst,
            sgst: $sgst,
            igst: $igst,
            total: $taxable->plus($cgst)->plus($sgst)->plus($igst),
        );
    }

    /** The same line with this taxable amount instead of qty × rate, and GST worked out on it (entries brought from Tally). */
    public function withTaxable(LineResult $r, string $taxable, string $gstRate, bool $interstate): LineResult
    {
        $target = Money::round2($taxable);
        if ($r->taxable->isEqualTo($target)) {
            return $r;
        }
        $tax = $this->line(new LineInput('1', (string) $target, '0', $gstRate), $interstate);

        return new LineResult(
            rate: $r->rate, gross: $r->gross, discountAmount: $r->discountAmount,
            taxable: $target, cgst: $tax->cgst, sgst: $tax->sgst, igst: $tax->igst, total: $tax->total,
        );
    }

    /**
     * Rate (4 dp) that makes a line's taxable amount (after discount, before GST) equal $taxable, so a typed
     * amount such as a rounded figure can set the rate (T-214). Works back rate = taxable ÷ (qty × (100 − disc%) ÷ 100),
     * grossed up by GST when the rate includes tax, then picks the 4-dp rate near it whose line() gives exactly
     * $taxable, or the closest one when no 4-dp rate can (very large quantities). Null when qty or (100 − disc%) is zero.
     */
    public function rateForTaxable(LineInput $in, string $taxable): ?string
    {
        $qty = Money::of($in->qty);
        $net = Money::of(100)->minus(Money::of($in->discountPct));
        $target = Money::round2($taxable);
        if (! $qty->isPositive() || ! $net->isPositive() || $target->isNegative()) {
            return null;
        }

        $rate = $target->multipliedBy(100)->dividedBy($qty->multipliedBy($net), 10, RoundingMode::HalfUp);
        $gstRate = Money::of($in->gstRate);
        if ($in->rateIncludesTax && ! $gstRate->isZero()) {
            $rate = $rate->multipliedBy($gstRate->plus(100))->dividedBy(100, 10, RoundingMode::HalfUp);
        }
        $rate = Money::round4($rate);

        $step = BigDecimal::of('0.0001');
        $best = null;
        $bestGap = null;
        foreach ([0, -1, 1, -2, 2, -3, 3, -4, 4, -5, 5] as $k) {
            $candidate = $rate->plus($step->multipliedBy($k));
            if ($candidate->isNegative()) {
                continue;
            }
            $got = $this->line(new LineInput($in->qty, (string) $candidate, $in->discountPct, $in->gstRate, $in->rateIncludesTax), false)->taxable;
            $gap = $got->minus($target)->abs();
            if ($gap->isZero()) {
                return (string) $candidate;
            }
            if ($bestGap === null || $gap->isLessThan($bestGap)) {
                [$best, $bestGap] = [$candidate, $gap];
            }
        }

        return $best === null ? null : (string) $best;
    }

    /** @param list<LineResult> $lines */
    public function totals(array $lines, bool $roundOff): TotalsResult
    {
        $taxable = Money::sum(array_map(fn (LineResult $l) => $l->taxable, $lines))->toScale(2);
        $cgst = Money::sum(array_map(fn (LineResult $l) => $l->cgst, $lines))->toScale(2);
        $sgst = Money::sum(array_map(fn (LineResult $l) => $l->sgst, $lines))->toScale(2);
        $igst = Money::sum(array_map(fn (LineResult $l) => $l->igst, $lines))->toScale(2);
        $before = $taxable->plus($cgst)->plus($sgst)->plus($igst);
        $grand = $roundOff ? $before->toScale(0, RoundingMode::HalfUp)->toScale(2) : $before;

        return new TotalsResult($taxable, $cgst, $sgst, $igst, $before, $grand->minus($before), $grand);
    }
}
