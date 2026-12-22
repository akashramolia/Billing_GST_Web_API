<?php

declare(strict_types=1);

use App\Domain\Gst\GstCalculator;
use App\Domain\Gst\LineInput;

// T-214: a typed line amount (after discount, before GST) sets the rate; the server must give that amount back.
function taxableFor(LineInput $in, string $rate): string
{
    return (string) (new GstCalculator)->line(new LineInput($in->qty, $rate, $in->discountPct, $in->gstRate, $in->rateIncludesTax), false)->taxable;
}

it('works the rate back from a rounded amount', function (string $qty, string $disc, string $gst, bool $incl, string $amount, string $rate) {
    $in = new LineInput($qty, '0', $disc, $gst, $incl);
    $got = (new GstCalculator)->rateForTaxable($in, $amount);
    expect($got)->toBe($rate)->and(taxableFor($in, $got))->toBe($amount);
})->with([
    'plain' => ['2', '0', '18', false, '500.00', '250.0000'],
    'thirds' => ['3', '0', '18', false, '100.00', '33.3333'],
    'with discount' => ['10', '10', '18', false, '900.00', '100.0000'],
    'odd discount' => ['7', '2.5', '5', false, '1000.00', '146.5201'],
    'fractional qty' => ['1.250', '0', '12', false, '99.00', '79.2000'],
    'rate includes GST' => ['1', '0', '18', true, '100.00', '118.0000'],
]);

it('picks the nearest rate when qty is too large for an exact 4-dp rate', function () {
    $in = new LineInput('1000', '0', '0', '18');
    $rate = (new GstCalculator)->rateForTaxable($in, '12345.67');
    expect($rate)->toBe('12.3457')->and(taxableFor($in, $rate))->toBe('12345.70');
});

it('gives no rate when qty is zero or the discount is 100%', function () {
    $calc = new GstCalculator;
    expect($calc->rateForTaxable(new LineInput('0', '0'), '100'))->toBeNull()
        ->and($calc->rateForTaxable(new LineInput('5', '0', '100'), '100'))->toBeNull()
        ->and($calc->rateForTaxable(new LineInput('5', '0'), '-1'))->toBeNull();
});

it('gives a zero rate for a zero amount', function () {
    expect((new GstCalculator)->rateForTaxable(new LineInput('4', '0', '0', '18'), '0'))->toBe('0.0000');
});
