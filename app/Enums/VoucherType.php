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
    case DeliveryChallan = 'delivery_challan';
    case Proforma = 'proforma';
    case PurchaseChallan = 'purchase_challan';
    case StockJournal = 'stock_journal';
    case GstExpense = 'gst_expense';
    case AssetPurchase = 'asset_purchase';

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
            self::DeliveryChallan => 'Delivery Challan',
            self::Proforma => 'Proforma Invoice',
            self::PurchaseChallan => 'Purchase Challan',
            self::StockJournal => 'Stock Voucher',
            self::GstExpense => 'GST Expense',
            self::AssetPurchase => 'Fixed Asset',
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
            self::DeliveryChallan => 'DC',
            self::Proforma => 'PI',
            self::PurchaseChallan => 'PCH',
            self::StockJournal => 'STK',
            self::GstExpense => 'EXP',
            self::AssetPurchase => 'AST',
        };
    }

    /** Voucher types that carry item lines with GST. */
    public function hasItems(): bool
    {
        return in_array($this, [
            self::Sales, self::Purchase, self::CreditNote, self::DebitNote,
            self::DeliveryChallan, self::Proforma, self::PurchaseChallan, self::GstExpense, self::AssetPurchase,
        ], true);
    }

    /** True for sales-side documents (sales, credit note) — output tax. */
    public function isSalesSide(): bool
    {
        return in_array($this, [self::Sales, self::CreditNote, self::DeliveryChallan, self::Proforma], true);
    }

    /** GST lines that name a ledger and an amount instead of a product (module 26). */
    public function hasLedgerLines(): bool
    {
        return $this === self::GstExpense || $this === self::AssetPurchase;
    }

    /** Documents that never touch the accounts: no ledger entries, no Day Book, no GST reports (module 26). */
    public function isMemo(): bool
    {
        return in_array($this, [self::DeliveryChallan, self::Proforma, self::PurchaseChallan, self::StockJournal], true);
    }

    /** The bill a challan or proforma is turned into; null for every other type. */
    public function billedAs(): ?self
    {
        return match ($this) {
            self::DeliveryChallan, self::Proforma => self::Sales,
            self::PurchaseChallan => self::Purchase,
            default => null,
        };
    }

    /** @return list<self> documents that can be turned into this bill */
    public function sources(): array
    {
        return array_values(array_filter(self::cases(), fn (self $t) => $t->billedAs() === $this));
    }

    /** @return list<string> values of the types that never touch the accounts */
    public static function memoValues(): array
    {
        return array_values(array_map(fn (self $t) => $t->value, array_filter(self::cases(), fn (self $t) => $t->isMemo())));
    }

    /** @return list<string> values of the types whose GST can be claimed (purchases and expenses) */
    public static function inputTaxValues(): array
    {
        return [self::Purchase->value, self::GstExpense->value, self::AssetPurchase->value];
    }

    /** The built-in Tally voucher type this one is a kind of; null when it is not sent to Tally. */
    public function tallyParent(): ?string
    {
        return match (true) {
            $this->isMemo() => null,
            $this->hasLedgerLines() => self::Purchase->label(),
            default => $this->label(),
        };
    }

    /** @return list<self> */
    public static function sentToTally(): array
    {
        return array_values(array_filter(self::cases(), fn (self $t) => $t->tallyParent() !== null));
    }
}
