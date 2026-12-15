<?php

declare(strict_types=1);

namespace App\Domain\Gst;

use Brick\Math\BigDecimal;

final readonly class LineResult
{
    public function __construct(
        public BigDecimal $rate,
        public BigDecimal $gross,
        public BigDecimal $discountAmount,
        public BigDecimal $taxable,
        public BigDecimal $cgst,
        public BigDecimal $sgst,
        public BigDecimal $igst,
        public BigDecimal $total,
    ) {}

    public function tax(): BigDecimal
    {
        return $this->cgst->plus($this->sgst)->plus($this->igst);
    }
}
