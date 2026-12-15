<?php

declare(strict_types=1);

namespace App\Enums;

enum VoucherType: string
{
    case Sales = 'sales';
    case Purchase = 'purchase';
    case Receipt = 'receipt';
    case Payment = 'payment';
    case Journal = 'journal';
    case CreditNote = 'credit_note';
    case DebitNote = 'debit_note';

    public function label(): string
    {
        return match ($this) {
            self::Sales => 'Sales',
            self::Purchase => 'Purchase',
            self::Receipt => 'Receipt',
            self::Payment => 'Payment',
            self::Journal => 'Journal',
            self::CreditNote => 'Credit Note',
            self::DebitNote => 'Debit Note',
        };
    }

    public function defaultPrefix(): string
    {
        return match ($this) {
            self::Sales => 'INV',
            self::Purchase => 'PUR',
            self::Receipt => 'RCT',
            self::Payment => 'PMT',
            self::Journal => 'JV',
            self::CreditNote => 'CN',
            self::DebitNote => 'DN',
        };
    }

    /** Voucher types that carry item lines with GST. */
    public function hasItems(): bool
    {
        return in_array($this, [self::Sales, self::Purchase, self::CreditNote, self::DebitNote], true);
    }

    /** True for sales-side documents (sales, credit note) — output tax. */
    public function isSalesSide(): bool
    {
        return in_array($this, [self::Sales, self::CreditNote], true);
    }
}
