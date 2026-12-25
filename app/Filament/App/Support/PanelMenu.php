<?php

declare(strict_types=1);

namespace App\Filament\App\Support;

use App\Domain\Access\Access;
use App\Domain\Access\Permissions;
use App\Filament\App\Pages\AdminReports;
use App\Filament\App\Pages\BankBook;
use App\Filament\App\Pages\FinalAccountsReports;
use App\Filament\App\Pages\GstReports;
use App\Filament\App\Pages\LedgerReports;
use App\Filament\App\Pages\PortalReports;
use App\Filament\App\Pages\RegisterReports;
use App\Filament\App\Pages\Reports;
use App\Filament\App\Pages\StockReports;
use Filament\Facades\Filament;
use Filament\Navigation\NavigationGroup;
use Filament\Navigation\NavigationItem;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Str;

/**
 * The company menu in the order Akash gave on 24 Dec (nine headings). Pages and resources place themselves with
 * $navigationGroup / $navigationParentItem / $navigationSort; this class adds the headings, the sub-headings
 * (items without a page of their own) and one item per report.
 */
final class PanelMenu
{
    public const GROUPS = ['Masters', 'Billing', 'Accounting voucher', 'GST expenses voucher', 'Reports', 'Admin report', 'GST utility', 'Financial report', 'Tools & utilities'];

    /** Sub-headings: group => [label => [sort, icon]]. */
    private const HEADINGS = [
        'Billing' => [
            'Sales' => [1, Heroicon::OutlinedDocumentText],
            'Purchase' => [2, Heroicon::OutlinedShoppingCart],
            'Credit / debit note' => [3, Heroicon::OutlinedReceiptRefund],
            'E-way bill' => [5, Heroicon::OutlinedTruck],
            'E-invoice' => [6, Heroicon::OutlinedQrCode],
        ],
        'Accounting voucher' => ['Journals' => [3, Heroicon::OutlinedArrowsRightLeft]],
        'Reports' => [
            'Registers' => [1, Heroicon::OutlinedBookOpen],
            'Ledgers' => [2, Heroicon::OutlinedListBullet],
            'Stock report' => [3, Heroicon::OutlinedCube],
        ],
        'Admin report' => [
            'Sales report' => [1, Heroicon::OutlinedReceiptPercent],
            'Purchase report' => [2, Heroicon::OutlinedShoppingBag],
            'Outstanding report' => [3, Heroicon::OutlinedClock],
        ],
        'GST utility' => ['Rate-wise reports' => [99, Heroicon::OutlinedChartPie]],
        'Tools & utilities' => ['Data import & export' => [2, Heroicon::OutlinedArrowsUpDown],
            'Data backup & restore' => [3, Heroicon::OutlinedArchiveBox],
        ],
    ];

    /**
     * Reports in menu order: [group, sub-heading or null, page, report key, label].
     *
     * @var list<array{0: string, 1: ?string, 2: class-string<Reports>, 3: string, 4: string}>
     */
    private const REPORTS = [
        ['Billing', 'E-way bill', PortalReports::class, 'eway-bill-register', 'E-way bill register'],
        ['Billing', 'E-invoice', PortalReports::class, 'e-invoice-register', 'E-invoice register'],
        // Also under Reports → Registers; here as well so they are found next to the entries (Akash 25 Dec).
        ['Accounting voucher', null, RegisterReports::class, 'cash-book', 'Cash book'],
        ['Accounting voucher', null, BankBook::class, 'bank-book', 'Bank book'],
        ['Reports', 'Registers', RegisterReports::class, 'sales-register', 'GST sales register'],
        ['Reports', 'Registers', RegisterReports::class, 'sales-register-product', 'Product-wise sales register'],
        ['Reports', 'Registers', RegisterReports::class, 'purchase-register', 'GST purchase register'],
        ['Reports', 'Registers', RegisterReports::class, 'purchase-register-product', 'Product-wise purchase register'],
        ['Reports', 'Registers', RegisterReports::class, 'cash-book', 'Cash book'],
        ['Reports', 'Registers', BankBook::class, 'bank-book', 'Bank book'],
        ['Reports', 'Registers', RegisterReports::class, 'journal-register', 'Journal register'],
        ['Reports', 'Registers', RegisterReports::class, 'day-book', 'Day book'],
        ['Reports', 'Registers', RegisterReports::class, 'receipt-register', 'Receipt register'],
        ['Reports', 'Registers', RegisterReports::class, 'payment-register', 'Payment register'],
        ['Reports', 'Registers', RegisterReports::class, 'credit-note-register', 'Credit note register'],
        ['Reports', 'Registers', RegisterReports::class, 'debit-note-register', 'Debit note register'],
        ['Reports', 'Registers', RegisterReports::class, 'voucher-register', 'Voucher register'],
        ['Reports', 'Ledgers', LedgerReports::class, 'ledger', 'Ledger book'],
        ['Reports', 'Ledgers', LedgerReports::class, 'group-summary', 'Group summary'],
        ['Reports', 'Stock report', StockReports::class, 'stock-category-register', 'Stock categories register'],
        ['Reports', 'Stock report', StockReports::class, 'stock-current', 'Stock item register'],
        ['Reports', 'Stock report', StockReports::class, 'stock-register', 'Stock movement register'],
        ['Reports', 'Stock report', StockReports::class, 'hsn-summary', 'HSN summary'],
        ['Reports', 'Stock report', StockReports::class, 'quantity-product', 'Quantity sold'],
        ['Admin report', 'Sales report', AdminReports::class, 'sales-register-customer', 'Customer-wise sales'],
        ['Admin report', 'Sales report', AdminReports::class, 'sales-register-product', 'Product-wise sales'],
        ['Admin report', 'Sales report', AdminReports::class, 'sales-summary-monthly', 'Monthly sales'],
        ['Admin report', 'Sales report', AdminReports::class, 'sales-register-salesman', 'Salesman-wise sales'],
        ['Admin report', 'Purchase report', AdminReports::class, 'purchase-register-supplier', 'Supplier-wise purchase'],
        ['Admin report', 'Purchase report', AdminReports::class, 'purchase-register-product', 'Product-wise purchase'],
        ['Admin report', 'Purchase report', AdminReports::class, 'purchase-summary-monthly', 'Monthly purchase'],
        ['Admin report', 'Outstanding report', AdminReports::class, 'outstanding-customer', 'Customer outstanding'],
        ['Admin report', 'Outstanding report', AdminReports::class, 'outstanding-supplier', 'Supplier outstanding'],
        ['Admin report', 'Outstanding report', AdminReports::class, 'bill-wise', 'Bill-wise outstanding'],
        ['GST utility', null, GstReports::class, 'gstr-1', 'GSTR-1 / IFF'],
        ['GST utility', null, GstReports::class, 'gstr-3b', 'GSTR-3B'],
        ['GST utility', null, GstReports::class, 'gstr-2a', 'GSTR-2A'],
        ['GST utility', null, GstReports::class, 'gstr-2b', 'GSTR-2B'],
        ['GST utility', null, GstReports::class, 'gst-itc-register', 'GST ITC register'],
        ['GST utility', null, GstReports::class, 'gst-output-register', 'GST output register'],
        ['GST utility', 'Rate-wise reports', GstReports::class, 'gst-rate-wise', 'GST rate-wise'],
        ['GST utility', 'Rate-wise reports', GstReports::class, 'gst-input', 'GST input tax'],
        ['Financial report', null, FinalAccountsReports::class, 'trial-balance', 'Trial balance'],
        ['Financial report', null, FinalAccountsReports::class, 'balance-sheet', 'Balance sheet'],
        ['Financial report', null, FinalAccountsReports::class, 'profit-loss', 'Trading & profit loss'],
        ['Financial report', null, FinalAccountsReports::class, 'pl-summary', 'Profit & loss summary'],
    ];

    /** Icons of report items that sit straight under a heading. */
    private const ICONS = [
        'cash-book' => Heroicon::OutlinedBanknotes,
        'bank-book' => Heroicon::OutlinedBuildingLibrary,
        'gstr-1' => Heroicon::OutlinedArrowUpTray,
        'gstr-3b' => Heroicon::OutlinedCalculator,
        'gstr-2a' => Heroicon::OutlinedInboxArrowDown,
        'gstr-2b' => Heroicon::OutlinedInboxStack,
        'gst-itc-register' => Heroicon::OutlinedArrowDownOnSquare,
        'gst-output-register' => Heroicon::OutlinedArrowUpOnSquare,
        'trial-balance' => Heroicon::OutlinedScale,
        'balance-sheet' => Heroicon::OutlinedBuildingOffice,
        'profit-loss' => Heroicon::OutlinedPresentationChartLine,
        'pl-summary' => Heroicon::OutlinedDocumentChartBar,
    ];

    /** @return list<NavigationGroup> the entry headings start open and the rest folded; the browser remembers what the user opens */
    public static function groups(): array
    {
        return array_map(fn (string $name) => NavigationGroup::make($name)->collapsed(! in_array($name, ['Masters', 'Billing', 'Accounting voucher', 'GST expenses voucher'], true))->collapsible(), self::GROUPS);
    }

    /** @return list<NavigationItem> */
    public static function items(): array
    {
        $items = [];
        foreach (self::HEADINGS as $group => $headings) {
            foreach ($headings as $label => [$sort, $icon]) {
                $items[] = NavigationItem::make($label)->group($group)->icon($icon)->sort($sort)->extraAttributes(self::folding($group.'/'.$label))
                    ->visible(fn (): bool => self::hasItems($group, $label));
            }
        }
        foreach (self::REPORTS as $n => [$group, $parent, $page, $key, $label]) {
            $items[] = NavigationItem::make($label)->group($group)->parentItem($parent)->sort(10 + $n)
                ->icon($parent === null ? self::ICONS[$key] ?? Heroicon::OutlinedChartBar : null)
                ->visible(fn (): bool => Filament::getTenant() !== null && Access::can(Permissions::report($key)))
                ->url(fn (): string => $page::getUrl($page === BankBook::class ? [] : ['report' => $key]))
                ->isActiveWhen(fn (): bool => request()->routeIs($page::getRouteName()) && ($page === BankBook::class || (request()->query('report') ?: $page::sectionKeys()[0]) === $key));
        }

        return $items;
    }

    /** A sub-heading shows only when the user's role opens something under it (module 30). */
    private static function hasItems(string $group, string $heading): bool
    {
        foreach (self::REPORTS as [$g, $parent, , $key]) {
            if ($g === $group && $parent === $heading && Access::can(Permissions::report($key))) {
                return true;
            }
        }
        $panel = Filament::getCurrentOrDefaultPanel();
        foreach ([...($panel?->getResources() ?? []), ...($panel?->getPages() ?? [])] as $page) {
            if ($page::getNavigationParentItem() === $heading && $page::getNavigationGroup() === $group && $page::shouldRegisterNavigation() && $page::canAccess()) {
                return true;
            }
        }

        return false;
    }

    /**
     * Makes a sub-heading open and close its own items (Akash 25 Dec). It starts closed, opens by itself on a page
     * inside it, and the browser remembers what the user opened. The styles are in filament/theme-head.
     *
     * @return array<string, string>
     */
    private static function folding(string $key): array
    {
        $name = "'aristo-menu:".Str::slug($key)."'";

        return [
            'class' => 'aristo-fold',
            'tabindex' => '0',
            'x-data' => "{ open: \$el.classList.contains('fi-sidebar-item-has-active-child-items') || localStorage.getItem({$name}) === '1', toggle() { this.open = ! this.open; localStorage.setItem({$name}, this.open ? '1' : '0') } }",
            'x-bind:class' => "{ 'aristo-open': open }",
            'x-bind:aria-expanded' => 'open',
            'x-on:click' => "\$event.target.closest('li') === \$el && toggle()",
            'x-on:keydown.enter.self' => 'toggle()',
        ];
    }

    /**
     * Every report key the menu opens.
     *
     * @return list<string>
     */
    public static function reportKeys(): array
    {
        return array_values(array_unique(array_column(self::REPORTS, 3)));
    }
}
