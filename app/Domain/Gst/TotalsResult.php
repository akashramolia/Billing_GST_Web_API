<?php

declare(strict_types=1);

namespace App\Domain\Gst;

use Brick\Math\BigDecimal;

final readonly class TotalsResult
{
    public function __construct(
        public BigDecimal $taxable,
        public BigDecimal $cgst,
        public BigDecimal $sgst,
        public BigDecimal $igst,
        public BigDecimal $beforeRound,
        public BigDecimal $roundOff,
        public BigDecimal $grandTotal,
    ) {}
}
