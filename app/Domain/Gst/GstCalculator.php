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
