<?php

declare(strict_types=1);

namespace App\Domain\Accounting;

/**
 * The tax and round-off of a bill exactly as another program booked it (Tally sync, module 24). With these, the bill is
 * saved with that program's figures instead of ours, so both books agree to the paisa. Never filled from a request.
 */
final readonly class MirrorFigures
{
    public function __construct(
        public bool $interstate = false,
        public string $cgst = '0',
        public string $sgst = '0',
        public string $igst = '0',
        public string $roundOff = '0',
    ) {}
}
