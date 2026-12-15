<?php

declare(strict_types=1);

namespace App\Domain\Gst;

final readonly class LineInput
{
    public function __construct(
        public string $qty,
        public string $rate,
        public string $discountPct = '0',
        public string $gstRate = '0',
        public bool $rateIncludesTax = false,
    ) {}
}
