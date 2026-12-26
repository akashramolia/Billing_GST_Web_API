<?php

declare(strict_types=1);

namespace App\Domain\Reports;

use App\Domain\Accounting\LedgerBalances;
use App\Domain\Accounting\PostingEngine;
use App\Domain\Gst\Returns\Gstr1;
use App\Domain\Gst\Returns\ReturnPeriod;
use App\Domain\Inventory\FifoStockService;

/** Report key → instance. Keys are the API's /reports/{key}. */
final class ReportRegistry
{
    /** @return array<string, string> key => title */
    public static function catalogue(): array
    {
        $out = [];
        foreach (array_keys(self::factories()) as $key) {
            $out[$key] = self::make($key)->title();
        }

        return $out;
    }

    /** Validation for the P&L / Balance Sheet format options (T-142). @return array<string, list<string>> */
    public static function statementRules(): array
    {
        return [
            'style' => ['nullable', 'in:tally,miracle,standard'], 'detail' => ['nullable', 'in:detailed,condensed'],
            'layout' => ['nullable', 'in:horizontal,vertical'], 'scale' => ['nullable', 'in:none,thousands,lakhs,crores'],
            'expand' => ['nullable', 'boolean'], 'percent' => ['nullable', 'boolean'], 'show_zero' => ['nullable', 'boolean'],
            'profit_to_capital' => ['nullable', 'boolean'], 'gross_profit' => ['nullable', 'boolean'],
        ];
    }

    /** Validation for the return month, type and table of the GST returns (module 27). @return array<string, list<string>> */
    public static function returnRules(): array
    {
        return [
            'return_month' => ['nullable', 'date_format:Y-m'], 'return_type' => ['nullable', 'in:'.implode(',', ReturnPeriod::TYPES)],
            'return_table' => ['nullable', 'in:summary,'.implode(',', array_keys(Gstr1::TABLES))], 'match' => ['nullable', 'in:'.implode(',', array_keys(GstStatementReport::MATCH))],
        ];
    }

    public static function make(string $key): Report
    {
        $f = self::factories()[$key] ?? null;
        abort_if($f === null, 404);

        return $f();
    }

    /** @return array<string, \Closure(): Report> */
    private static function factories(): array
    {
        $fa = fn () => app(FinalAccounts::class);
        $lb = fn () => app(LedgerBalances::class);
        $pe = fn () => app(PostingEngine::class);

        return [
            // Billing & GST (module 16)
            'sales-register' => fn () => new SalesRegister,
            'sales-register-customer' => fn () => new ItemSalesReport('customer'),
            'sales-register-salesman' => fn () => new ItemSalesReport('salesman'),
            'sales-register-product' => fn () => new ItemSalesReport('product'),
            'sales-summary-monthly' => fn () => new MonthlySalesSummary,
            'gst-rate-wise' => fn () => new GstRateWise,
            'quantity-product' => fn () => new ItemSalesReport('product_qty'),
            'quantity-monthly' => fn () => new ItemSalesReport('month'),
            'quantity-category' => fn () => new ItemSalesReport('category'),
            'quantity-total' => fn () => new ItemSalesReport('total'),
            'hsn-summary' => fn () => new ItemSalesReport('hsn'),
            'stock-current' => fn () => new CurrentStock(app(FifoStockService::class)),
            'stock-register' => fn () => new StockRegister,
            'stock-category-register' => fn () => new StockCategoryRegister(app(FifoStockService::class)),
            'purchase-register' => fn () => new PurchaseRegister,
            'purchase-register-supplier' => fn () => new ItemSalesReport('customer', purchase: true),
            'purchase-register-product' => fn () => new ItemSalesReport('product', purchase: true),
            'purchase-summary-monthly' => fn () => new MonthlySalesSummary(purchase: true),
            'outstanding-customer' => fn () => new Outstanding($lb(), $pe(), 'customer'),
            'outstanding-supplier' => fn () => new Outstanding($lb(), $pe(), 'supplier'),
            'pl-summary' => fn () => new ProfitLoss($fa(), true),
            // Accounting (module 17)
            'day-book' => fn () => new DayBook,
            'cash-book' => fn () => new LedgerStatement($lb(), 'cash'),
            'bank-book' => fn () => new LedgerStatement($lb(), 'bank'),
            'ledger' => fn () => new LedgerStatement($lb(), 'ledger'),
            'group-summary' => fn () => new TrialBalance($fa(), 'group'),
            'trial-balance' => fn () => new TrialBalance($fa(), 'trial'),
            'profit-loss' => fn () => new ProfitLoss($fa()),
            'balance-sheet' => fn () => new BalanceSheet($fa()),
            'receivables' => fn () => new Outstanding($lb(), $pe(), 'customer'),
            'payables' => fn () => new Outstanding($lb(), $pe(), 'supplier'),
            'bill-wise' => fn () => new Outstanding($lb(), $pe(), 'bills'),
            'voucher-register' => fn () => new DayBook(null, 'voucher-register', 'Voucher Register'),
            'journal-register' => fn () => new DayBook('journal', 'journal-register', 'Journal Register'),
            'payment-register' => fn () => new DayBook('payment', 'payment-register', 'Payment Register'),
            'receipt-register' => fn () => new DayBook('receipt', 'receipt-register', 'Receipt Register'),
            'credit-note-register' => fn () => new DayBook('credit_note', 'credit-note-register', 'Credit Note Register'),
            'debit-note-register' => fn () => new DayBook('debit_note', 'debit-note-register', 'Debit Note Register'),
            'gst-output-register' => fn () => new GstRegister,
            'gst-itc-register' => fn () => new GstRegister(input: true),
            // E-way bills and e-invoices (module 28)
            'eway-bill-register' => fn () => new PortalRegister(eway: true),
            'e-invoice-register' => fn () => new PortalRegister(eway: false),
            // GST returns (module 27)
            'gstr-1' => fn () => new Gstr1Report,
            'gstr-3b' => fn () => new Gstr3bReport,
            'gstr-2a' => fn () => new GstStatementReport('2a'),
            'gstr-2b' => fn () => new GstStatementReport('2b'),
            'gst-output' => fn () => new GstRateWise,
            'gst-input' => fn () => new class extends GstRateWise
            {
                public function key(): string
                {
                    return 'gst-input';
                }

                public function title(): string
                {
                    return 'GST Input Tax Report';
                }

                protected function rows(array $f): array
                {
                    return parent::rows(['side' => 'input'] + $f);
                }
            },
        ];
    }
}
