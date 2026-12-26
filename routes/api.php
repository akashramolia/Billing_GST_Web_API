<?php

declare(strict_types=1);

use App\Domain\Accounting\AuditTrail;
use App\Exports\ReportExporter;
use App\Http\Controllers\Api\V1\Admin\AdminController;
use App\Http\Controllers\Api\V1\AppVersionController;
use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\BackupExportController;
use App\Http\Controllers\Api\V1\BankStatementController;
use App\Http\Controllers\Api\V1\CompanyController;
use App\Http\Controllers\Api\V1\EInvoiceController;
use App\Http\Controllers\Api\V1\EwayBillController;
use App\Http\Controllers\Api\V1\FinancialYearController;
use App\Http\Controllers\Api\V1\GroupController;
use App\Http\Controllers\Api\V1\GstRateController;
use App\Http\Controllers\Api\V1\GstStatementController;
use App\Http\Controllers\Api\V1\ImportController;
use App\Http\Controllers\Api\V1\LedgerController;
use App\Http\Controllers\Api\V1\LookupController;
use App\Http\Controllers\Api\V1\MonthLockController;
use App\Http\Controllers\Api\V1\PortalLoginController;
use App\Http\Controllers\Api\V1\ProductController;
use App\Http\Controllers\Api\V1\PurchaseBillPdfController;
use App\Http\Controllers\Api\V1\ReportController;
use App\Http\Controllers\Api\V1\RestoreController;
use App\Http\Controllers\Api\V1\SalesmanController;
use App\Http\Controllers\Api\V1\TallyConnectorController;
use App\Http\Controllers\Api\V1\TallyExportController;
use App\Http\Controllers\Api\V1\TeamController;
use App\Http\Controllers\Api\V1\VoucherController;
use App\Http\Controllers\Api\V1\WhatsAppController;
use App\Http\Controllers\Api\WhatsAppWebhookController;
use App\Http\Middleware\SetCompanyContext;
use App\Http\Resources\ApiResponse;
use App\Models\AccountGroup;
use App\Models\Company;
use App\Models\PortalLogin;
use App\Models\Product;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

/*
| REST API v1 — contract: docs/modules/22-rest-api.md. Prefix: /api/v1 (served at /billing/api/v1).
*/

Route::name('api.')->group(function () {
    // Public auth.
    Route::middleware('throttle:auth')->prefix('auth')->name('auth.')->group(function () {
        Route::post('register', [AuthController::class, 'register'])->name('register');
        Route::post('login', [AuthController::class, 'login'])->name('login');
        Route::post('forgot-password', [AuthController::class, 'forgotPassword'])->name('forgot');
        Route::post('reset-password', [AuthController::class, 'resetPassword'])->name('reset');
    });

    // Force-update check (T-123), no auth: the app calls it at startup and on resume.
    Route::get('app/version-check', [AppVersionController::class, 'check'])->middleware('throttle:60,1')->name('app.version-check');

    // Global lookups (no auth needed for reference data).
    Route::get('states', [LookupController::class, 'states']);
    Route::get('units', [LookupController::class, 'units']);
    Route::get('gst-rates', [LookupController::class, 'gstRates']);
    Route::get('invoice-templates', [LookupController::class, 'invoiceTemplates']);
    Route::get('import-templates/{type}', [ImportController::class, 'template'])->name('import-template');

    // WhatsApp Cloud API webhook (module 33), no login: Meta signs every post. {key} = a business's own Meta app.
    Route::get('whatsapp/webhook/{key?}', [WhatsAppWebhookController::class, 'verify'])->where('key', '[A-Za-z0-9]{32,64}')->middleware('throttle:60,1')->name('whatsapp.verify');
    Route::post('whatsapp/webhook/{key?}', [WhatsAppWebhookController::class, 'receive'])->where('key', '[A-Za-z0-9]{32,64}')->middleware('throttle:600,1')->name('whatsapp.webhook');

    // Windows connector for Tally (module 24). Its token reaches one company's sync and nothing else.
    Route::prefix('tally-connector')->name('tally.')->group(function () {
        Route::post('pair', [TallyConnectorController::class, 'pair'])->middleware('throttle:auth')->name('pair');
        Route::middleware(['tally.connector', 'throttle:tally'])->group(function () {
            Route::post('poll', [TallyConnectorController::class, 'poll'])->name('poll');
            Route::post('tasks/{id}/result', [TallyConnectorController::class, 'result'])->whereNumber('id')->name('result');
        });
    });

    // Platform admin API (module 02, T-049). Not behind account.active: admins have no subscriber account.
    Route::middleware(['auth:sanctum', 'platform.admin', 'throttle:api'])->prefix('admin')->name('admin.')->group(function () {
        Route::get('stats', [AdminController::class, 'stats'])->name('stats');
        Route::get('accounts', [AdminController::class, 'accounts'])->name('accounts');
        Route::post('accounts', [AdminController::class, 'storeAccount'])->name('accounts.store');
        Route::get('accounts/{id}', [AdminController::class, 'showAccount'])->whereNumber('id')->name('accounts.show');
        Route::post('accounts/{id}/suspend', [AdminController::class, 'suspend'])->whereNumber('id')->name('accounts.suspend');
        Route::post('accounts/{id}/reactivate', [AdminController::class, 'reactivate'])->whereNumber('id')->name('accounts.reactivate');
        Route::post('accounts/{id}/impersonate', [AdminController::class, 'impersonate'])->whereNumber('id')->name('accounts.impersonate');
        Route::get('accounts/{id}/month-locks', [MonthLockController::class, 'adminIndex'])->whereNumber('id')->name('accounts.month-locks');
        Route::delete('accounts/{id}/month-locks/{lock}', [MonthLockController::class, 'adminDestroy'])->whereNumber(['id', 'lock'])->name('accounts.month-locks.unlock');
        // Platform (super) admin only (T-04A).
        Route::middleware('super.admin')->group(function () {
            Route::get('plans', [AdminController::class, 'plans'])->name('plans');
            Route::post('plans', [AdminController::class, 'storePlan'])->name('plans.store');
            Route::put('plans/{id}', [AdminController::class, 'updatePlan'])->whereNumber('id')->name('plans.update');
            Route::get('app-versions', [AppVersionController::class, 'index'])->name('app-versions');
            Route::post('app-versions', [AppVersionController::class, 'store'])->name('app-versions.store');
            Route::put('app-versions/{id}', [AppVersionController::class, 'update'])->whereNumber('id')->name('app-versions.update');
            Route::delete('app-versions/{id}', [AppVersionController::class, 'destroy'])->whereNumber('id')->name('app-versions.destroy');
            Route::get('admins', [AdminController::class, 'admins'])->name('admins');
            Route::post('admins', [AdminController::class, 'storeAdmin'])->name('admins.store');
            Route::put('admins/{id}', [AdminController::class, 'updateAdmin'])->whereNumber('id')->name('admins.update');
            Route::put('accounts/{id}/admin', [AdminController::class, 'assignAdmin'])->whereNumber('id')->name('accounts.admin');
        });
    });

    Route::middleware(['auth:sanctum', 'account.active', 'throttle:api'])->group(function () {
        Route::prefix('auth')->name('auth.')->group(function () {
            Route::post('logout', [AuthController::class, 'logout'])->name('logout');
            Route::post('email/resend', [AuthController::class, 'resendVerification'])->middleware('throttle:3,1')->name('resend');
            Route::get('me', [AuthController::class, 'me'])->name('me');
            Route::put('me', [AuthController::class, 'updateMe'])->name('me.update');
            Route::put('password', [AuthController::class, 'changePassword'])->name('password');
            Route::get('devices', [AuthController::class, 'devices'])->name('devices');
            Route::delete('devices/{id}', [AuthController::class, 'revokeDevice'])->name('devices.revoke');
            Route::post('delete-account', [AuthController::class, 'deleteAccount'])->name('delete');
            Route::post('impersonation/end', [AuthController::class, 'endImpersonation'])->name('impersonation.end');
        });

        Route::post('tools/validate-gstin', [LookupController::class, 'validateGstin']);
        Route::middleware(SetCompanyContext::class)->group(function () {
            Route::get('tools/fetch-gstin', [LookupController::class, 'gstinLookupStatus']);
            Route::post('tools/fetch-gstin', [LookupController::class, 'fetchGstin']);
            Route::get('reports', [ReportController::class, 'index']);
        });
        Route::get('exports/{export}', [BackupExportController::class, 'show'])->whereNumber('export');

        Route::get('companies', [CompanyController::class, 'index']);
        Route::post('companies', [CompanyController::class, 'store'])->middleware('role:owner');

        // The owner's users and their roles (module 30).
        Route::middleware('role:owner')->group(function () {
            Route::get('users', [TeamController::class, 'users']);
            Route::post('users', [TeamController::class, 'storeUser']);
            Route::put('users/{id}', [TeamController::class, 'updateUser'])->whereNumber('id');
            Route::delete('users/{id}', [TeamController::class, 'destroyUser'])->whereNumber('id');
            Route::post('users/{id}/password-link', [TeamController::class, 'passwordLink'])->whereNumber('id')->middleware('throttle:exports');
            Route::get('roles', [TeamController::class, 'roles']);
            Route::post('roles', [TeamController::class, 'storeRole']);
            Route::put('roles/{id}', [TeamController::class, 'updateRole'])->whereNumber('id');
            Route::delete('roles/{id}', [TeamController::class, 'destroyRole'])->whereNumber('id');
        });

        Route::prefix('companies/{company}')->middleware(['company', 'role'])->group(function () {
            Route::get('/', [CompanyController::class, 'show']);
            Route::put('/', [CompanyController::class, 'update']);
            Route::delete('/', [CompanyController::class, 'destroy']);
            Route::post('logo', [CompanyController::class, 'logo']);
            Route::get('logo', [CompanyController::class, 'showLogo'])->name('company.logo');
            Route::post('invoice-qr', [CompanyController::class, 'storeQr']);
            Route::get('settings', [CompanyController::class, 'settings']);
            Route::post('backup-export', [BackupExportController::class, 'store'])->middleware('throttle:exports');
            Route::get('exports/tally-sales', [TallyExportController::class, 'sales'])->middleware('throttle:exports');
            Route::get('exports/excel', [TallyExportController::class, 'excel'])->middleware('throttle:exports');
            Route::get('exports/books-xml', [TallyExportController::class, 'books'])->middleware('throttle:exports');
            Route::put('settings', [CompanyController::class, 'updateSettings']);
            Route::get('dashboard', [ReportController::class, 'dashboard']);

            Route::get('financial-years', [FinancialYearController::class, 'index']);
            Route::post('financial-years', [FinancialYearController::class, 'store']);
            Route::post('financial-years/{financialYear}/lock', [FinancialYearController::class, 'lock']);
            Route::post('financial-years/{financialYear}/unlock', [FinancialYearController::class, 'unlock']);
            Route::get('month-locks', [MonthLockController::class, 'index']);
            Route::post('month-locks', [MonthLockController::class, 'store']);
            Route::delete('month-locks/{month}', [MonthLockController::class, 'destroy']);
            Route::get('voucher-series', [FinancialYearController::class, 'seriesIndex']);
            Route::post('voucher-series', [FinancialYearController::class, 'seriesStore']);
            Route::put('voucher-series/{series}', [FinancialYearController::class, 'seriesUpdate']);

            Route::apiResource('groups', GroupController::class);
            Route::get('groups/{group}/audit', fn (Company $company, AccountGroup $group) => ApiResponse::data(AuditTrail::present($group)));
            Route::get('groups/{group}/summary', fn (Request $r, Company $company, AccountGroup $group) => app(ReportController::class)->show($r->merge(['group_id' => $group->id]), $company, 'group-summary', app(ReportExporter::class)));

            Route::apiResource('ledgers', LedgerController::class);
            Route::get('ledgers/{ledger}/statement', [LedgerController::class, 'statement']);
            Route::get('ledgers/{ledger}/balance', [LedgerController::class, 'balance']);
            Route::get('ledgers/{ledger}/outstanding-bills', [LedgerController::class, 'outstandingBills']);
            Route::get('ledgers/{ledger}/audit', [LedgerController::class, 'audit']);

            foreach (['clients' => 'customer', 'suppliers' => 'supplier'] as $path => $party) {
                Route::get($path, [LedgerController::class, 'index'])->defaults('party', $party);
                Route::post($path, [LedgerController::class, 'store'])->defaults('party', $party);
                Route::get("{$path}/{ledger}", [LedgerController::class, 'show'])->defaults('party', $party);
                Route::put("{$path}/{ledger}", [LedgerController::class, 'update'])->defaults('party', $party);
                Route::delete("{$path}/{ledger}", [LedgerController::class, 'destroy'])->defaults('party', $party);
                Route::get("{$path}/{ledger}/history", [LedgerController::class, 'history'])->defaults('party', $party);
                Route::get("{$path}/{ledger}/audit", [LedgerController::class, 'audit'])->defaults('party', $party);
                Route::get("{$path}/{ledger}/outstanding", [LedgerController::class, 'outstandingBills'])->defaults('party', $party);
                Route::get("{$path}/{ledger}/statement", [LedgerController::class, 'statement'])->defaults('party', $party);
            }

            Route::get('categories', [ProductController::class, 'categories']);
            Route::post('categories', [ProductController::class, 'storeCategory']);
            Route::put('categories/{category}', [ProductController::class, 'updateCategory']);
            Route::delete('categories/{category}', [ProductController::class, 'destroyCategory']);
            Route::get('units', [ProductController::class, 'units']);
            Route::post('units', [ProductController::class, 'storeUnit']);
            Route::delete('units/{unit}', [ProductController::class, 'destroyUnit']);
            Route::apiResource('products', ProductController::class);
            Route::get('products/{product}/stock-ledger', [ProductController::class, 'stockLedger']);
            Route::get('products/{product}/audit', fn (Company $company, Product $product) => ApiResponse::data(AuditTrail::present($product)));
            Route::get('stock', [ProductController::class, 'stock']);

            Route::get('gst-rates', [GstRateController::class, 'index']);
            Route::post('gst-rates', [GstRateController::class, 'store']);
            Route::put('gst-rates/{gstRate}', [GstRateController::class, 'update']);
            Route::delete('gst-rates/{gstRate}', [GstRateController::class, 'destroy']);
            Route::get('salesmen', [SalesmanController::class, 'index']);
            Route::post('salesmen', [SalesmanController::class, 'store']);
            Route::put('salesmen/{salesman}', [SalesmanController::class, 'update']);
            Route::delete('salesmen/{salesman}', [SalesmanController::class, 'destroy']);

            $types = [
                'sales-invoices' => 'sales', 'purchases' => 'purchase', 'receipts' => 'receipt', 'payments' => 'payment',
                'journals' => 'journal', 'credit-notes' => 'credit_note', 'debit-notes' => 'debit_note',
                'delivery-challans' => 'delivery_challan', 'proforma-invoices' => 'proforma', 'purchase-challans' => 'purchase_challan',
                'stock-vouchers' => 'stock_journal', 'gst-expenses' => 'gst_expense', 'fixed-assets' => 'asset_purchase',
            ];
            // A supplier's bill read from its PDF (module 29); before purchases/{voucher}.
            Route::post('purchases/from-pdf', [PurchaseBillPdfController::class, 'read'])->middleware('throttle:exports');
            Route::post('purchases/from-pdf/check', [PurchaseBillPdfController::class, 'check']);
            Route::post('purchases/from-pdf/save', [PurchaseBillPdfController::class, 'save']);
            foreach ($types as $path => $type) {
                Route::get($path, [VoucherController::class, 'index'])->defaults('type', $type);
                Route::post($path, [VoucherController::class, 'store'])->defaults('type', $type);
                Route::post("{$path}/calculate", [VoucherController::class, 'calculate'])->defaults('type', $type);
                Route::get("{$path}/{voucher}", [VoucherController::class, 'show'])->defaults('type', $type);
                Route::put("{$path}/{voucher}", [VoucherController::class, 'update'])->defaults('type', $type);
                Route::delete("{$path}/{voucher}", [VoucherController::class, 'destroy'])->defaults('type', $type);
                Route::post("{$path}/{voucher}/cancel", [VoucherController::class, 'cancel'])->defaults('type', $type);
                Route::post("{$path}/{voucher}/duplicate", [VoucherController::class, 'duplicate'])->defaults('type', $type);
                Route::get("{$path}/{voucher}/pdf", [VoucherController::class, 'pdf'])->defaults('type', $type)->middleware('throttle:exports');
                Route::post("{$path}/{voucher}/share-link", [VoucherController::class, 'shareLink'])->defaults('type', $type);
            }
            // WhatsApp (module 33).
            Route::post('sales-invoices/{voucher}/whatsapp-reminder', [WhatsAppController::class, 'remind'])->defaults('type', 'sales')->middleware('throttle:exports');
            Route::get('whatsapp-messages', [WhatsAppController::class, 'index']);
            // Challans or proformas of one party as an unsaved bill (module 26).
            Route::post('vouchers/bill-payload', [VoucherController::class, 'billPayload']);
            Route::get('vouchers', [VoucherController::class, 'index']);
            Route::get('vouchers/{voucher}', [VoucherController::class, 'show']);
            Route::delete('vouchers/{voucher}', [VoucherController::class, 'destroy']);
            Route::get('vouchers/{voucher}/history', [VoucherController::class, 'history']);
            Route::get('vouchers/{voucher}/pdf', [VoucherController::class, 'pdf'])->middleware('throttle:exports');
            Route::delete('share-links/{sharedLink}', [VoucherController::class, 'revokeShareLink']);

            Route::get('reports/{key}', [ReportController::class, 'show'])->middleware('throttle:reports');

            Route::get('bank-statements', [BankStatementController::class, 'index']);
            Route::post('bank-statements', [BankStatementController::class, 'store'])->middleware('throttle:exports');
            Route::get('bank-statements/{bankStatement}', [BankStatementController::class, 'show']);
            Route::post('bank-statements/{bankStatement}/password', [BankStatementController::class, 'password'])->middleware('throttle:exports');
            Route::put('bank-statements/{bankStatement}/lines', [BankStatementController::class, 'updateLines']);
            Route::put('bank-statements/{bankStatement}/lines/{line}', [BankStatementController::class, 'updateLine'])->whereNumber('line');
            Route::post('bank-statements/{bankStatement}/commit', [BankStatementController::class, 'commit']);
            Route::delete('bank-statements/{bankStatement}', [BankStatementController::class, 'destroy']);

            Route::get('gst-statements', [GstStatementController::class, 'index']);
            Route::post('gst-statements', [GstStatementController::class, 'store'])->middleware('throttle:exports');
            Route::delete('gst-statements/{gstStatement}', [GstStatementController::class, 'destroy']);

            // E-way bills and e-invoices (module 28).
            Route::get('eway-bills', [EwayBillController::class, 'index']);
            Route::get('eway-bills/pending', [EwayBillController::class, 'pending']);
            Route::post('eway-bills', [EwayBillController::class, 'store']);
            Route::post('eway-bills/file', [EwayBillController::class, 'file'])->middleware('throttle:exports');
            Route::post('eway-bills/{ewayBill}/number', [EwayBillController::class, 'number']);
            Route::post('eway-bills/{ewayBill}/cancel', [EwayBillController::class, 'cancel']);
            Route::get('eway-bills/{ewayBill}/pdf', [EwayBillController::class, 'pdf'])->middleware('throttle:exports');
            Route::get('e-invoices', [EInvoiceController::class, 'index']);
            Route::get('e-invoices/pending', [EInvoiceController::class, 'pending']);
            Route::post('e-invoices', [EInvoiceController::class, 'store']);
            Route::post('e-invoices/file', [EInvoiceController::class, 'file'])->middleware('throttle:exports');
            Route::post('e-invoices/import', [EInvoiceController::class, 'import'])->middleware('throttle:exports');
            Route::post('e-invoices/{eInvoice}/cancel', [EInvoiceController::class, 'cancel']);
            Route::get('portal-logins', [PortalLoginController::class, 'index']);
            Route::put('portal-logins/{service}', [PortalLoginController::class, 'update'])->whereIn('service', array_keys(PortalLogin::SERVICES));
            Route::delete('portal-logins/{service}', [PortalLoginController::class, 'destroy'])->whereIn('service', array_keys(PortalLogin::SERVICES));

            Route::post('restores', [RestoreController::class, 'store'])->middleware('throttle:exports');
            Route::post('restores/{restore}/start', [RestoreController::class, 'start'])->whereNumber('restore')->middleware('throttle:exports');
            Route::get('restores/{restore}', [RestoreController::class, 'show'])->whereNumber('restore');

            Route::post('imports', [ImportController::class, 'store']);
            Route::get('imports/{import}', [ImportController::class, 'show']);
            Route::post('imports/{import}/commit', [ImportController::class, 'commit']);
        });
    });
});
