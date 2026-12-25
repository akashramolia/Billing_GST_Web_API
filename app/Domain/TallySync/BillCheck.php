<?php

declare(strict_types=1);

namespace App\Domain\TallySync;

use App\Models\Voucher;
use App\Models\VoucherItem;
use App\Support\Money;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

/**
 * Whether a bill brought in from Tally looks right in Aristo. Its ledgers always get Tally's amounts; which of them are
 * items, and at what GST rate, is worked out by VoucherMapper, and that is what can go wrong on an unusual entry.
 */
final class BillCheck
{
    /** What the user should look at, or null when the items explain the GST and most of the bill. */
    public static function problem(Voucher $voucher): ?string
    {
        if (! $voucher->voucher_type->hasItems() || $voucher->isCancelled()) {
            return null;
        }
        $voucher->loadMissing('items');
        $byItems = Money::sum($voucher->items->map(fn (VoucherItem $i) => Money::of($i->taxable_amount)->multipliedBy(Money::of($i->gst_rate))->dividedBy(100, 4, RoundingMode::HalfUp))->all());
        $tax = Money::sum([$voucher->cgst_total, $voucher->sgst_total, $voucher->igst_total]);
        // Each line may be rounded on its own.
        $slack = BigDecimal::one()->plus(BigDecimal::of($voucher->items->count())->multipliedBy('0.01'));
        if ($byItems->minus($tax)->abs()->isGreaterThan($slack)) {
            return 'Please check this bill: the GST in Tally is ₹ '.Money::format(Money::str($tax)).', but the items and their GST rates here make ₹ '.Money::format(Money::str($byItems)).'. The total and the ledgers are as in Tally.';
        }
        $charges = Money::sum($voucher->items->filter(fn (VoucherItem $i) => $i->isOtherCharge($voucher))->map(fn (VoucherItem $i) => Money::of($i->line_total)->abs())->all());
        if ($charges->isGreaterThan(Money::of($voucher->taxable_total)->abs())) {
            return 'Please check this bill: charges of ₹ '.Money::format(Money::str($charges)).' are more than its items (₹ '.Money::format((string) $voucher->taxable_total).'). One of them may be an item. The total and the ledgers are as in Tally.';
        }

        return null;
    }
}
