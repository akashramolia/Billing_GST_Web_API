<?php

declare(strict_types=1);

namespace App\Domain\Access;

use App\Enums\PartyType;
use App\Enums\VoucherType;
use App\Models\User;

/**
 * What a role can allow (module 30). A permission is "area.action", for example "sales.create".
 * The role form on the web and in the app, the menus, the pages and the API all read this list.
 */
final class Permissions
{
    public const ACTIONS = ['view' => 'View', 'create' => 'Add', 'edit' => 'Edit', 'delete' => 'Cancel & delete', 'use' => 'Allowed'];

    private const ALL = ['view', 'create', 'edit', 'delete'];

    /** Every login may do it (own profile, names in dropdowns of a form that is itself allowed, company name). */
    public const ANY = 'any';

    /** Only the owner of the account, never a role. */
    public const OWNER = 'owner';

    /** Names in dropdowns: open to whoever enters vouchers or opens reports. */
    public const LOOKUP = 'lookup';

    /** @var array<string, array{group: string, label: string, actions: list<string>}> */
    public const AREAS = [
        'sales' => ['group' => 'Billing', 'label' => 'Sales invoices, proforma, delivery challans', 'actions' => self::ALL],
        'purchases' => ['group' => 'Billing', 'label' => 'Purchase bills, purchase challans', 'actions' => self::ALL],
        'notes' => ['group' => 'Billing', 'label' => 'Credit and debit notes', 'actions' => self::ALL],
        'stock_vouchers' => ['group' => 'Billing', 'label' => 'Stock vouchers', 'actions' => self::ALL],
        'eway' => ['group' => 'Billing', 'label' => 'E-way bills and e-invoices', 'actions' => ['view', 'create', 'delete']],
        'receipts' => ['group' => 'Accounting', 'label' => 'Receipts', 'actions' => self::ALL],
        'payments' => ['group' => 'Accounting', 'label' => 'Payments', 'actions' => self::ALL],
        'journals' => ['group' => 'Accounting', 'label' => 'Journals', 'actions' => self::ALL],
        'expenses' => ['group' => 'Accounting', 'label' => 'GST expenses and fixed assets', 'actions' => self::ALL],
        'clients' => ['group' => 'Masters', 'label' => 'Clients', 'actions' => self::ALL],
        'suppliers' => ['group' => 'Masters', 'label' => 'Suppliers', 'actions' => self::ALL],
        'products' => ['group' => 'Masters', 'label' => 'Products, categories, units', 'actions' => self::ALL],
        'ledgers' => ['group' => 'Masters', 'label' => 'Ledgers and accounting groups', 'actions' => self::ALL],
        'other_masters' => ['group' => 'Masters', 'label' => 'Salesmen and GST rates', 'actions' => self::ALL],
        'dashboard' => ['group' => 'Reports', 'label' => 'Dashboard figures', 'actions' => ['view']],
        'sales_reports' => ['group' => 'Reports', 'label' => 'Sales reports', 'actions' => ['view']],
        'purchase_reports' => ['group' => 'Reports', 'label' => 'Purchase reports', 'actions' => ['view']],
        'outstanding' => ['group' => 'Reports', 'label' => 'Outstanding reports', 'actions' => ['view']],
        'stock_reports' => ['group' => 'Reports', 'label' => 'Stock reports', 'actions' => ['view']],
        'books' => ['group' => 'Reports', 'label' => 'Cash book, bank book, day book, ledgers', 'actions' => ['view']],
        'gst_reports' => ['group' => 'Reports', 'label' => 'GST returns and GST reports', 'actions' => ['view', 'edit']],
        'final_accounts' => ['group' => 'Reports', 'label' => 'Trial balance, profit & loss, balance sheet', 'actions' => ['view']],
        'company' => ['group' => 'Settings and tools', 'label' => 'Company settings, numbering, years, month lock', 'actions' => ['use']],
        'import' => ['group' => 'Settings and tools', 'label' => 'Import data', 'actions' => ['use']],
        'backup' => ['group' => 'Settings and tools', 'label' => 'Backup and data export', 'actions' => ['use']],
        'tally_sync' => ['group' => 'Settings and tools', 'label' => 'Tally sync', 'actions' => ['use']],
    ];

    /** Areas where bills and vouchers are entered. */
    private const ENTRY = ['sales', 'purchases', 'notes', 'stock_vouchers', 'receipts', 'payments', 'journals', 'expenses', 'eway'];

    /** Area of each report of ReportRegistry. */
    private const REPORTS = [
        'sales_reports' => ['sales-register', 'sales-register-customer', 'sales-register-salesman', 'sales-register-product', 'sales-summary-monthly',
            'quantity-product', 'quantity-monthly', 'quantity-category', 'quantity-total', 'credit-note-register'],
        'purchase_reports' => ['purchase-register', 'purchase-register-supplier', 'purchase-register-product', 'purchase-summary-monthly', 'debit-note-register'],
        'outstanding' => ['outstanding-customer', 'outstanding-supplier', 'receivables', 'payables', 'bill-wise'],
        'stock_reports' => ['stock-current', 'stock-register', 'stock-category-register'],
        'books' => ['day-book', 'cash-book', 'bank-book', 'ledger', 'group-summary', 'voucher-register', 'journal-register', 'payment-register', 'receipt-register'],
        'gst_reports' => ['gst-rate-wise', 'hsn-summary', 'gst-output-register', 'gst-itc-register', 'gst-output', 'gst-input', 'gstr-1', 'gstr-3b', 'gstr-2a', 'gstr-2b'],
        'eway' => ['eway-bill-register', 'e-invoice-register'],
        'final_accounts' => ['trial-balance', 'profit-loss', 'balance-sheet', 'pl-summary'],
    ];

    /** Permission that opens a report; a report missing from the list is for the owner only. */
    public static function report(string $key): string
    {
        foreach (self::REPORTS as $area => $keys) {
            if (in_array($key, $keys, true)) {
                return $area.'.view';
            }
        }

        return self::OWNER;
    }

    public static function voucherArea(VoucherType $type): string
    {
        return match ($type) {
            VoucherType::Sales, VoucherType::Proforma, VoucherType::DeliveryChallan => 'sales',
            VoucherType::Purchase, VoucherType::PurchaseChallan => 'purchases',
            VoucherType::CreditNote, VoucherType::DebitNote => 'notes',
            VoucherType::Receipt => 'receipts',
            VoucherType::Payment => 'payments',
            VoucherType::Journal => 'journals',
            VoucherType::GstExpense, VoucherType::AssetPurchase => 'expenses',
            VoucherType::StockJournal => 'stock_vouchers',
        };
    }

    /** Clients and suppliers are ledgers too, but have an area of their own. */
    public static function partyArea(?PartyType $type): string
    {
        return match ($type) {
            PartyType::Customer => 'clients', PartyType::Supplier => 'suppliers', null => 'ledgers',
        };
    }

    /**
     * Voucher types this user may see.
     *
     * @return list<string>
     */
    public static function visibleTypes(User $user): array
    {
        return array_values(array_map(fn (VoucherType $t): string => $t->value, array_filter(VoucherType::cases(), fn (VoucherType $t): bool => $user->allows(self::voucherArea($t).'.view'))));
    }

    /**
     * Permissions of which one is enough to read names for dropdowns.
     *
     * @return list<string>
     */
    public static function lookups(): array
    {
        $out = [];
        foreach (self::ENTRY as $area) {
            array_push($out, $area.'.create', $area.'.edit');
        }
        foreach (self::AREAS as $area => $a) {
            if ($a['group'] === 'Reports' && $area !== 'dashboard') {
                $out[] = $area.'.view';
            }
        }

        return $out;
    }

    /**
     * Keeps known areas and actions only, in list order. Adding, editing or deleting needs the list, so it brings View along.
     *
     * @param  array<mixed>  $given  area => actions
     * @return array<string, list<string>>
     */
    public static function clean(array $given): array
    {
        $out = [];
        foreach (self::AREAS as $area => $a) {
            $picked = is_array($given[$area] ?? null) ? $given[$area] : [];
            $actions = array_values(array_filter($a['actions'], fn (string $x): bool => in_array($x, $picked, true)));
            if ($actions !== [] && in_array('view', $a['actions'], true) && ! in_array('view', $actions, true)) {
                array_unshift($actions, 'view');
            }
            if ($actions !== []) {
                $out[$area] = $actions;
            }
        }

        return $out;
    }

    /** @return array<string, list<string>> */
    public static function everything(): array
    {
        return array_map(fn (array $a): array => $a['actions'], self::AREAS);
    }

    /**
     * Roles every account starts with; the owner can change or delete them.
     *
     * @return array<string, array<string, list<string>>> name => permissions
     */
    public static function defaults(): array
    {
        $all = self::everything();
        $view = array_filter(array_map(fn (array $x): array => array_values(array_intersect($x, ['view'])), $all));

        return [
            'Manager' => $all,
            'Accountant' => array_diff_key($all, ['company' => 1, 'tally_sync' => 1]),
            'Billing operator' => [
                'sales' => ['view', 'create', 'edit'], 'eway' => ['view', 'create'], 'receipts' => ['view', 'create'],
                'clients' => ['view', 'create', 'edit'], 'products' => ['view'],
            ],
            'View only' => $view,
        ];
    }

    /**
     * For the role forms.
     *
     * @return list<array{key: string, group: string, label: string, actions: list<array{key: string, label: string}>}>
     */
    public static function catalogue(): array
    {
        $out = [];
        foreach (self::AREAS as $key => $a) {
            $out[] = ['key' => $key, 'group' => $a['group'], 'label' => $a['label'],
                'actions' => array_map(fn (string $x): array => ['key' => $x, 'label' => self::ACTIONS[$x]], $a['actions'])];
        }

        return $out;
    }
}
