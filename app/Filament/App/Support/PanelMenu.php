<?php

declare(strict_types=1);

namespace App\Filament\App\Support;

use App\Domain\Access\Access;
use App\Filament\App\Pages\AdminReports;
use App\Filament\App\Pages\BackupExport;
use App\Filament\App\Pages\BankBook;
use App\Filament\App\Pages\Dashboard;
use App\Filament\App\Pages\EInvoiceCancel;
use App\Filament\App\Pages\EInvoiceGenerate;
use App\Filament\App\Pages\EInvoiceLogin;
use App\Filament\App\Pages\EwayBillCancel;
use App\Filament\App\Pages\EwayBillGenerate;
use App\Filament\App\Pages\EwayBillLogin;
use App\Filament\App\Pages\EwayBillPrint;
use App\Filament\App\Pages\ExportExcel;
use App\Filament\App\Pages\ExportXml;
use App\Filament\App\Pages\FinalAccountsReports;
use App\Filament\App\Pages\GstReports;
use App\Filament\App\Pages\ImportData;
use App\Filament\App\Pages\ImportFlipkart;
use App\Filament\App\Pages\ImportMeesho;
use App\Filament\App\Pages\ImportSalesXml;
use App\Filament\App\Pages\LedgerReports;
use App\Filament\App\Pages\MonthLocks;
use App\Filament\App\Pages\Plans;
use App\Filament\App\Pages\PortalReports;
use App\Filament\App\Pages\PurchaseFromPdf;
use App\Filament\App\Pages\RegisterReports;
use App\Filament\App\Pages\Reports;
use App\Filament\App\Pages\RestoreCompany;
use App\Filament\App\Pages\RestoreYear;
use App\Filament\App\Pages\StockReports;
use App\Filament\App\Pages\TallySync;
use App\Filament\App\Pages\WhatsApp;
use App\Filament\App\Pages\YearlyBackup;
use App\Filament\App\Resources\Categories\CategoryResource;
use App\Filament\App\Resources\Clients\ClientResource;
use App\Filament\App\Resources\CreditNotes\CreditNoteResource;
use App\Filament\App\Resources\CreditNotesWithoutStock\CreditNoteWithoutStockResource;
use App\Filament\App\Resources\DebitNotes\DebitNoteResource;
use App\Filament\App\Resources\DebitNotesWithoutStock\DebitNoteWithoutStockResource;
use App\Filament\App\Resources\DeliveryChallans\DeliveryChallanResource;
use App\Filament\App\Resources\FinancialYears\FinancialYearResource;
use App\Filament\App\Resources\FixedAssets\FixedAssetResource;
use App\Filament\App\Resources\Groups\GroupResource;
use App\Filament\App\Resources\GstExpenses\GstExpenseResource;
use App\Filament\App\Resources\GstRates\GstRateResource;
use App\Filament\App\Resources\Journals\JournalResource;
use App\Filament\App\Resources\Ledgers\LedgerResource;
use App\Filament\App\Resources\Payments\PaymentResource;
use App\Filament\App\Resources\Products\ProductResource;
use App\Filament\App\Resources\ProformaInvoices\ProformaInvoiceResource;
use App\Filament\App\Resources\PurchaseChallans\PurchaseChallanResource;
use App\Filament\App\Resources\Purchases\PurchaseResource;
use App\Filament\App\Resources\Receipts\ReceiptResource;
use App\Filament\App\Resources\Roles\RoleResource;
use App\Filament\App\Resources\SalesInvoices\SalesInvoiceResource;
use App\Filament\App\Resources\Salesmen\SalesmanResource;
use App\Filament\App\Resources\StockVouchers\StockVoucherResource;
use App\Filament\App\Resources\Suppliers\SupplierResource;
use App\Filament\App\Resources\Users\UserResource;
use App\Filament\App\Resources\VoucherSeries\VoucherSeriesResource;
use Filament\Pages\Page;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;

use function Filament\Support\original_request;

/**
 * The company menu, exactly as Akash listed it on 24 Dec (nine headings, same names, order and levels). What is not
 * in that list sits under "Other", so the nine headings hold only the listed items. A new page or resource must be
 * added here; PanelMenuTest names the ones that are missing. The look is in filament/app/menu.blade.php.
 *
 * @phpstan-type Entry array{label: string, url: string, active: bool}
 * @phpstan-type Node array{label: string, key: string, active: bool, url?: string, children?: list<array<string, mixed>>, icon?: Heroicon, color?: string}
 */
final class PanelMenu
{
    /** Heading => [icon, colour of its icon, line and dots]. */
    public const HEADINGS = [
        'Masters' => [Heroicon::OutlinedRectangleStack, '#1B27C1'],
        'Billing' => [Heroicon::OutlinedDocumentText, '#0F9D58'],
        'Accounting Voucher' => [Heroicon::OutlinedBanknotes, '#7C3AED'],
        'GST Expenses Voucher' => [Heroicon::OutlinedReceiptPercent, '#D97706'],
        'Reports' => [Heroicon::OutlinedChartBar, '#0891B2'],
        'Admin Report' => [Heroicon::OutlinedPresentationChartLine, '#DB2777'],
        'GST Utility' => [Heroicon::OutlinedCalculator, '#DC2626'],
        'Financial Report' => [Heroicon::OutlinedScale, '#4F46E5'],
        'Tools & Utilities' => [Heroicon::OutlinedWrenchScrewdriver, '#0D9488'],
        'Other' => [Heroicon::OutlinedSquares2x2, '#64748B'],
    ];

    /**
     * Label => page or resource, [report page, report key, return type], or a list of the same one level down.
     *
     * @return array<string, array<string, mixed>>
     */
    public static function tree(): array
    {
        return [
            'Masters' => [
                'Clients' => ClientResource::class,
                'Suppliers' => SupplierResource::class,
                'Ledgers' => LedgerResource::class,
                'Accounting Groups' => GroupResource::class,
                'Products' => ProductResource::class,
                'Product Categories' => CategoryResource::class,
                'GST Tax Masters' => GstRateResource::class,
            ],
            'Billing' => [
                'Sales' => [
                    'Sales Invoice' => SalesInvoiceResource::class,
                    'Delivery Challan' => DeliveryChallanResource::class,
                    'Proforma Invoice' => ProformaInvoiceResource::class,
                ],
                'Purchase' => [
                    'Purchase Invoice' => PurchaseResource::class,
                    'Purchase Challan' => PurchaseChallanResource::class,
                ],
                'Credit / Debit Note' => [
                    'Credit Note with Stock' => CreditNoteResource::class,
                    'Debit Note with Stock' => DebitNoteResource::class,
                ],
                'Stock Voucher' => StockVoucherResource::class,
                'E-Way Bill' => [
                    'Generate E-Way Bill' => EwayBillGenerate::class,
                    'Cancel E-Way Bill' => EwayBillCancel::class,
                    'E-Way Bill Register' => [PortalReports::class, 'eway-bill-register'],
                    'Print E-Way Bill' => EwayBillPrint::class,
                ],
                'E-Invoice' => [
                    'Generate E-Invoice' => EInvoiceGenerate::class,
                    'Cancel E-Invoice' => EInvoiceCancel::class,
                    'E-Invoice Register' => [PortalReports::class, 'e-invoice-register'],
                ],
            ],
            'Accounting Voucher' => [
                'Payment Voucher' => PaymentResource::class,
                'Receipt Voucher' => ReceiptResource::class,
                'Journals' => [
                    'Journal Voucher' => JournalResource::class,
                    'Credit Note without Stock' => CreditNoteWithoutStockResource::class,
                    'Debit Note without Stock' => DebitNoteWithoutStockResource::class,
                ],
            ],
            'GST Expenses Voucher' => [
                'GST Expenses Voucher' => GstExpenseResource::class,
                'Fixed Asset GST Voucher' => FixedAssetResource::class,
            ],
            'Reports' => [
                'Register' => [
                    'Sales Register' => [
                        'GST Sales Register' => [RegisterReports::class, 'sales-register'],
                        'Product Wise Sales Register' => [RegisterReports::class, 'sales-register-product'],
                    ],
                    'Purchase Register' => [
                        'GST Purchase Register' => [RegisterReports::class, 'purchase-register'],
                        'Product Wise Purchase Register' => [RegisterReports::class, 'purchase-register-product'],
                    ],
                    'Cashbook Register' => [RegisterReports::class, 'cash-book'],
                    'Bank Book Register' => BankBook::class,
                    'Journal Register' => [RegisterReports::class, 'journal-register'],
                ],
                'Ledgers' => [LedgerReports::class, 'ledger'],
                'Stock Report' => [
                    'Stock Categories Register' => [StockReports::class, 'stock-category-register'],
                    'Stock Item Register' => [StockReports::class, 'stock-current'],
                    'Stock Movement Register' => [StockReports::class, 'stock-register'],
                    'HSN Summary' => [StockReports::class, 'hsn-summary'],
                ],
            ],
            'Admin Report' => [
                'Sales Report' => [
                    'Customer Wise' => [AdminReports::class, 'sales-register-customer'],
                    'Product Wise' => [AdminReports::class, 'sales-register-product'],
                    'Monthly' => [AdminReports::class, 'sales-summary-monthly'],
                    'Salesmen Wise' => [AdminReports::class, 'sales-register-salesman'],
                ],
                'Purchase Report' => [
                    'Supplier Wise' => [AdminReports::class, 'purchase-register-supplier'],
                    'Product Wise' => [AdminReports::class, 'purchase-register-product'],
                    'Monthly' => [AdminReports::class, 'purchase-summary-monthly'],
                ],
                'Outstanding Report' => [
                    'Customer Outstanding' => [AdminReports::class, 'outstanding-customer'],
                    'Supplier Outstanding' => [AdminReports::class, 'outstanding-supplier'],
                    'Bill Wise Outstanding' => [AdminReports::class, 'bill-wise'],
                ],
            ],
            'GST Utility' => [
                'GSTR 1 Return' => [
                    'GSTR 1 Monthly Return' => [GstReports::class, 'gstr-1'],
                    'GSTR IFF Return' => [GstReports::class, 'gstr-1', 'iff'],
                ],
                'GSTR 3B Return' => [GstReports::class, 'gstr-3b'],
                'GSTR 2A Return' => [GstReports::class, 'gstr-2a'],
                'GSTR 2B Return' => [GstReports::class, 'gstr-2b'],
                'GST ITC Register' => [GstReports::class, 'gst-itc-register'],
                'GST Output Register' => [GstReports::class, 'gst-output-register'],
            ],
            'Financial Report' => [
                'Trial Balance' => [FinalAccountsReports::class, 'trial-balance'],
                'Balance Sheet' => [FinalAccountsReports::class, 'balance-sheet'],
                'Trading & Profit Loss' => [FinalAccountsReports::class, 'profit-loss'],
            ],
            'Tools & Utilities' => [
                'Invoice and Voucher Numbering' => VoucherSeriesResource::class,
                'Data Import Export' => [
                    'Data Export Excel' => ExportExcel::class,
                    'Data Export XML' => ExportXml::class,
                    'Data Import Excel' => ImportData::class,
                    'Data Import XML' => ImportSalesXml::class,
                ],
                'Data Backup & Restore' => [
                    'Company Backup' => BackupExport::class,
                    'Yearly Backup' => YearlyBackup::class,
                    'Company Restore' => RestoreCompany::class,
                    'Yearly Restore' => RestoreYear::class,
                ],
                'E-Way Bill Login User Credential' => EwayBillLogin::class,
                'E-Invoice Login User Credential' => EInvoiceLogin::class,
            ],
            'Other' => [
                'Salesmen' => SalesmanResource::class,
                'Purchase Bill from PDF' => PurchaseFromPdf::class,
                'Online Sales Import' => [
                    'Meesho' => ImportMeesho::class,
                    'Flipkart' => ImportFlipkart::class,
                ],
                'Tally Sync' => TallySync::class,
                'WhatsApp' => WhatsApp::class,
                'More Reports' => [
                    'Day Book' => [RegisterReports::class, 'day-book'],
                    'Receipt Register' => [RegisterReports::class, 'receipt-register'],
                    'Payment Register' => [RegisterReports::class, 'payment-register'],
                    'Credit Note Register' => [RegisterReports::class, 'credit-note-register'],
                    'Debit Note Register' => [RegisterReports::class, 'debit-note-register'],
                    'Voucher Register' => [RegisterReports::class, 'voucher-register'],
                    'Group Summary' => [LedgerReports::class, 'group-summary'],
                    'Quantity Sold' => [
                        'Quantity Product Wise' => [StockReports::class, 'quantity-product'],
                        'Quantity Monthly' => [StockReports::class, 'quantity-monthly'],
                        'Quantity Category Wise' => [StockReports::class, 'quantity-category'],
                        'Quantity Total' => [StockReports::class, 'quantity-total'],
                    ],
                    'GST Rate Wise' => [GstReports::class, 'gst-rate-wise'],
                    'GST Input Tax' => [GstReports::class, 'gst-input'],
                    'Profit & Loss Summary' => [FinalAccountsReports::class, 'pl-summary'],
                ],
                'Settings' => [
                    'Financial Years' => FinancialYearResource::class,
                    'Month Lock' => MonthLocks::class,
                    'Users' => UserResource::class,
                    'Roles' => RoleResource::class,
                    'Plans' => Plans::class,
                ],
            ],
        ];
    }

    /**
     * What this user may open, for the view. A heading with nothing under it is left out (module 30).
     *
     * @return list<Node>
     */
    public static function nodes(): array
    {
        $nodes = [['label' => 'Dashboard', 'key' => 'dashboard', 'icon' => Heroicon::OutlinedHome, 'color' => self::HEADINGS['Masters'][1],
            'url' => Dashboard::getUrl(), 'active' => original_request()->routeIs(Dashboard::getRouteName())]];
        foreach (self::level(self::tree(), '') as $node) {
            [$icon, $color] = self::HEADINGS[$node['label']];
            $nodes[] = $node + ['icon' => $icon, 'color' => $color];
        }

        return $nodes;
    }

    /**
     * @param  array<string, mixed>  $entries
     * @return list<Node>
     */
    private static function level(array $entries, string $path): array
    {
        $nodes = [];
        foreach ($entries as $label => $target) {
            $key = $path.$label;
            if (is_array($target) && ! array_is_list($target)) {
                $children = self::level($target, $key.'/');
                if ($children !== []) {
                    $nodes[] = ['label' => $label, 'key' => $key, 'children' => $children, 'active' => in_array(true, array_column($children, 'active'), true)];
                }

                continue;
            }
            $entry = is_array($target) ? self::report($target) : self::page($target);
            if ($entry !== null) {
                $nodes[] = ['label' => $label, 'key' => $key] + $entry;
            }
        }

        return $nodes;
    }

    /**
     * @param  class-string<Page>|class-string<resource>  $page
     * @return array{url: string, active: bool}|null
     */
    private static function page(string $page): ?array
    {
        if (! $page::canAccess() || ($page !== BankBook::class && ! $page::shouldRegisterNavigation())) {
            return null;
        }
        $route = is_subclass_of($page, Resource::class) ? $page::getRouteBaseName().'.*' : $page::getRouteName();

        return ['url' => $page::getUrl(), 'active' => original_request()->routeIs($route)];
    }

    /**
     * @param  array{0: class-string<Reports>, 1: string, 2?: string}  $target
     * @return array{url: string, active: bool}|null
     */
    private static function report(array $target): ?array
    {
        [$page, $key] = $target;
        $type = $target[2] ?? null;
        if (! Access::report($key)) {
            return null;
        }
        $request = original_request();
        $active = $request->routeIs($page::getRouteName()) && ($request->query('report') ?: $page::sectionKeys()[0]) === $key
            && ($key !== 'gstr-1' || ($request->query('return_type') === 'iff') === ($type === 'iff'));

        return ['url' => $page::getUrl(array_filter(['report' => $key, 'return_type' => $type])), 'active' => $active];
    }

    /**
     * Headings above a report and its own name, as in the menu.
     *
     * @return list<string>
     */
    public static function trail(string $page, string $report, ?string $returnType = null): array
    {
        $find = function (array $entries) use (&$find, $page, $report, $returnType): array {
            foreach ($entries as $label => $target) {
                if (is_array($target) && ! array_is_list($target)) {
                    $inside = $find($target);
                    if ($inside !== []) {
                        return [(string) $label, ...$inside];
                    }
                } elseif ($target === $page || $target === [$page, $report, $returnType] || ($target === [$page, $report] && ($report !== 'gstr-1' || $returnType !== 'iff'))) {
                    return [(string) $label];
                }
            }

            return [];
        };

        return $find(self::tree());
    }

    /**
     * Every page, resource and report key in the menu.
     *
     * @return list<string>
     */
    public static function targets(): array
    {
        $found = [];
        $walk = function (array $entries) use (&$walk, &$found): void {
            foreach ($entries as $target) {
                if (is_array($target) && ! array_is_list($target)) {
                    $walk($target);
                } else {
                    $found[] = is_array($target) ? $target[1] : $target;
                }
            }
        };
        $walk(self::tree());

        return array_values(array_unique($found));
    }

    /**
     * Every report key the menu opens.
     *
     * @return list<string>
     */
    public static function reportKeys(): array
    {
        return [...array_values(array_filter(self::targets(), fn (string $t): bool => ! class_exists($t))), 'bank-book'];
    }
}
