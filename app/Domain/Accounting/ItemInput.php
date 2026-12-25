<?php

declare(strict_types=1);

namespace App\Domain\Accounting;

/**
 * One line of a voucher. For item vouchers: product line. For receipt/payment/journal
 * and financial notes: ledger line with amount.
 */
final readonly class ItemInput
{
    /** @param list<array{type: string, bill_reference_id?: int|null, amount: string}> $allocations */
    public function __construct(
        public ?int $productId = null,
        public ?int $ledgerId = null,
        public ?string $description = null,
        public string $qty = '0',
        public string $rate = '0',
        public string $discountPct = '0',
        public ?string $gstRate = null,
        public ?string $amount = null,
        public ?string $drCr = null,
        public ?string $narration = null,
        public ?string $hsnSac = null,
        public array $allocations = [],
        /** Taxable amount exactly as in the other program or file (Tally sync and Meesho import only; never from a request). */
        public ?string $taxable = null,
        /** Post this product line to this sales/purchase ledger (Tally sync only; never from a request). */
        public ?int $postTo = null,
    ) {}

    /** @param array<string, mixed> $a */
    public static function fromArray(array $a): self
    {
        $s = fn (string $k): ?string => isset($a[$k]) && $a[$k] !== '' ? (string) $a[$k] : null;

        return new self(
            productId: isset($a['product_id']) ? (int) $a['product_id'] : null,
            ledgerId: isset($a['ledger_id']) ? (int) $a['ledger_id'] : null,
            description: $s('description'),
            qty: $s('qty') ?? '0',
            rate: $s('rate') ?? '0',
            discountPct: $s('discount_pct') ?? '0',
            gstRate: $s('gst_rate'),
            amount: $s('amount'),
            // Stock vouchers say in / out; it is kept as Dr / Cr.
            drCr: match ($a['direction'] ?? null) {
                'in' => 'dr', 'out' => 'cr', default => $s('dr_cr')
            },
            narration: $s('narration'),
            hsnSac: $s('hsn_sac'),
            allocations: array_values($a['allocations'] ?? []),
        );
    }
}
