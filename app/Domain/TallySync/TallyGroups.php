<?php

declare(strict_types=1);

namespace App\Domain\TallySync;

use App\Domain\Export\TallyMasters;

/** Tally's built-in groups and voucher types, and what they are here. */
final class TallyGroups
{
    /** Tally's other built-in groups, which Aristo does not have by default: name => built-in parent. */
    private const EXTRA = [
        'Bank OD A/c' => 'Loans (Liability)',
        'Secured Loans' => 'Loans (Liability)',
        'Unsecured Loans' => 'Loans (Liability)',
        'Deposits (Asset)' => 'Current Assets',
        'Loans & Advances (Asset)' => 'Current Assets',
        'Provisions' => 'Current Liabilities',
    ];

    /** Second names Tally gives some of its groups. */
    private const ALIASES = [
        'Income (Direct)' => 'direct_income', 'Income (Indirect)' => 'indirect_income', 'Expenses (Direct)' => 'direct_expenses',
        'Expenses (Indirect)' => 'indirect_expenses', 'Retained Earnings' => 'reserves', 'Bank OCC A/c' => null,
    ];

    /** Tally's base voucher types that Aristo keeps => our voucher type (contra is saved as a journal). */
    public const VOUCHER_KINDS = [
        'Sales' => 'sales', 'Purchase' => 'purchase', 'Receipt' => 'receipt', 'Payment' => 'payment', 'Contra' => 'contra',
        'Journal' => 'journal', 'Credit Note' => 'credit_note', 'Debit Note' => 'debit_note',
    ];

    /** Tally's base types for documents outside the accounts. The sync leaves them out; XML files carry them (module 21). */
    public const MEMO_KINDS = ['Delivery Note' => 'delivery_challan', 'Receipt Note' => 'purchase_challan', 'Stock Journal' => 'stock_journal'];

    /** Our system_key for a built-in Tally group, null for any other group. */
    public static function systemKey(string $name): ?string
    {
        static $map = null;
        if ($map === null) {
            $map = [];
            foreach (TallyMasters::RESERVED_GROUPS as $key => $tally) {
                $map[TallyXml::key($tally)] = $key;
            }
            foreach (self::ALIASES as $tally => $key) {
                if ($key !== null) {
                    $map[TallyXml::key($tally)] = $key;
                }
            }
        }

        return $map[TallyXml::key($name)] ?? null;
    }

    /** Parent of a built-in Tally group that has no counterpart here. */
    public static function extraParent(string $name): ?string
    {
        foreach (self::EXTRA as $group => $parent) {
            if (TallyXml::key($group) === TallyXml::key($name)) {
                return $parent;
            }
        }

        return null;
    }
}
