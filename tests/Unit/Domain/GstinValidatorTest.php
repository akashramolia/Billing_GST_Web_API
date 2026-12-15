<?php

declare(strict_types=1);

use App\Domain\Gst\GstinValidator;

it('accepts a valid GSTIN and extracts PAN', function () {
    expect(GstinValidator::errors('27AAPFU0939F1ZV', '27'))->toBe([])
        ->and(GstinValidator::panFrom('27AAPFU0939F1ZV'))->toBe('AAPFU0939F');
});

it('rejects bad checksum, bad format and state mismatch', function () {
    expect(GstinValidator::errors('27AAPFU0939F1ZA'))->not->toBe([])
        ->and(GstinValidator::errors('27AAPFU0939F'))->not->toBe([])
        ->and(GstinValidator::errors('27AAPFU0939F1ZV', '24'))->not->toBe([]);
});
