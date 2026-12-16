<?php

declare(strict_types=1);

use App\Domain\Gst\GstinValidator;
use App\Filament\App\Support\GstinPan;

/** A GSTIN with a correct check digit, built from its first 14 characters. */
function gstinWithChecksum(string $first14): string
{
    return $first14.GstinValidator::checksumChar($first14);
}

it('gives the PAN from a new valid GSTIN', function () {
    expect(GstinPan::panFor(gstinWithChecksum('24ABCDE1234F1Z'), null))->toBe('ABCDE1234F');
});

it('reads a lower case or padded GSTIN', function () {
    $gstin = strtolower(gstinWithChecksum('27PQRSX6789K1Z'));

    expect(GstinPan::panFor("  {$gstin} ", ''))->toBe('PQRSX6789K');
});

it('gives the new PAN when the GSTIN changes to another valid one', function () {
    expect(GstinPan::panFor(gstinWithChecksum('24LMNOP4321Q1Z'), gstinWithChecksum('24ABCDE1234F1Z')))->toBe('LMNOP4321Q');
});

it('leaves the PAN alone while the GSTIN is incomplete or invalid', function (?string $gstin) {
    expect(GstinPan::panFor($gstin, null))->toBeNull();
})->with([
    'empty' => [''],
    'null' => [null],
    'part typed' => ['24ABCDE12'],
    'bad format' => ['24ABCDE1234F1X5'],
    'bad check digit' => [substr(gstinWithChecksum('24ABCDE1234F1Z'), 0, 14).(gstinWithChecksum('24ABCDE1234F1Z')[14] === 'A' ? 'B' : 'A')],
]);

it('leaves a hand typed PAN alone when the GSTIN did not really change', function () {
    $gstin = gstinWithChecksum('24ABCDE1234F1Z');

    expect(GstinPan::panFor(strtolower($gstin), $gstin))->toBeNull();
});
