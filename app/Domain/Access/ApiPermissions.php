<?php

declare(strict_types=1);

namespace App\Domain\Access;

use App\Enums\VoucherType;
use App\Models\Ledger;
use App\Models\SharedLink;
use App\Models\Voucher;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;

/**
 * Permission of every /companies/{company}/... route (module 30). A new route has to be added here;
 * until then only the owner can use it, and UsersAndRolesTest names it.
 */
final class ApiPermissions
{
    private const PREFIX = 'api/v1/companies/{company}';

    /** "METHOD path" => permission. Voucher and ledger routes are worked out from the record in of(). */
    private const ROUTES = [
        // Company and its settings. Forms need the settings, so reading them is open.
        'GET ' => Permissions::ANY, 'PUT ' => 'company.use', 'DELETE ' => Permissions::OWNER,
        'GET logo' => Permissions::ANY, 'POST logo' => 'company.use',
        'GET invoice-qr' => Permissions::ANY, 'POST invoice-qr' => 'company.use', 'DELETE invoice-qr' => 'company.use',
        'GET settings' => Permissions::ANY, 'PUT settings' => 'company.use',
        'GET financial-years' => Permissions::ANY, 'POST financial-years' => 'company.use',
        'POST financial-years/{financialYear}/lock' => 'company.use', 'POST financial-years/{financialYear}/unlock' => Permissions::OWNER,
        'GET month-locks' => Permissions::ANY, 'POST month-locks' => 'company.use', 'DELETE month-locks/{month}' => Permissions::OWNER,
        'GET voucher-series' => Permissions::ANY, 'POST voucher-series' => 'company.use', 'PUT voucher-series/{series}' => 'company.use',
        'GET whatsapp-messages' => 'company.use',
        'GET portal-logins' => 'company.use', 'PUT portal-logins/{service}' => 'company.use', 'DELETE portal-logins/{service}' => 'company.use',

        'GET dashboard' => 'dashboard.view',
        'POST backup-export' => 'backup.use', 'GET exports/tally-sales' => 'backup.use', 'GET exports/books-xml' => 'backup.use', 'GET exports/excel' => 'backup.use',
        'POST imports' => 'import.use', 'GET imports/{import}' => 'import.use', 'POST imports/{import}/commit' => 'import.use',
        'POST restores' => Permissions::OWNER, 'POST restores/{restore}/start' => Permissions::OWNER, 'GET restores/{restore}' => Permissions::OWNER,

        // Masters.
        'GET groups' => 'ledgers.view|lookup', 'POST groups' => 'ledgers.create', 'GET groups/{group}' => 'ledgers.view',
        'PUT groups/{group}' => 'ledgers.edit', 'DELETE groups/{group}' => 'ledgers.delete',
        'GET groups/{group}/audit' => 'ledgers.view', 'GET groups/{group}/summary' => 'books.view',
        'GET ledgers' => 'ledgers.view|lookup', 'POST ledgers' => 'ledgers.create',
        'GET clients' => 'clients.view|lookup', 'POST clients' => 'clients.create',
        'GET suppliers' => 'suppliers.view|lookup', 'POST suppliers' => 'suppliers.create',
        'GET categories' => 'products.view|lookup', 'POST categories' => 'products.create',
        'PUT categories/{category}' => 'products.edit', 'DELETE categories/{category}' => 'products.delete',
        'GET units' => 'products.view|lookup', 'POST units' => 'products.create', 'DELETE units/{unit}' => 'products.delete',
        'GET products' => 'products.view|lookup', 'POST products' => 'products.create', 'GET products/{product}' => 'products.view|lookup',
        'PUT products/{product}' => 'products.edit', 'DELETE products/{product}' => 'products.delete',
        'GET products/{product}/stock-ledger' => 'products.view|stock_reports.view', 'GET products/{product}/audit' => 'products.view',
        'GET stock' => 'products.view|stock_reports.view',
        'GET gst-rates' => Permissions::ANY, 'POST gst-rates' => 'other_masters.create',
        'PUT gst-rates/{gstRate}' => 'other_masters.edit', 'DELETE gst-rates/{gstRate}' => 'other_masters.delete',
        'GET salesmen' => 'other_masters.view|lookup', 'POST salesmen' => 'other_masters.create',
        'PUT salesmen/{salesman}' => 'other_masters.edit', 'DELETE salesmen/{salesman}' => 'other_masters.delete',

        // Purchase bill from the supplier's PDF (T-247).
        'POST purchases/from-pdf' => 'purchases.create', 'POST purchases/from-pdf/check' => 'purchases.create', 'POST purchases/from-pdf/save' => 'purchases.create',
        // VoucherController::billPayload also asks for View on each challan or proforma.
        'POST vouchers/bill-payload' => 'sales.create|purchases.create',

        // Bank statement import is for the main admin and group admins, who work as the owner (module 25).
        'GET bank-statements' => Permissions::OWNER, 'POST bank-statements' => Permissions::OWNER, 'GET bank-statements/{bankStatement}' => Permissions::OWNER,
        'POST bank-statements/{bankStatement}/password' => Permissions::OWNER, 'PUT bank-statements/{bankStatement}/lines' => Permissions::OWNER,
        'PUT bank-statements/{bankStatement}/lines/{line}' => Permissions::OWNER, 'POST bank-statements/{bankStatement}/commit' => Permissions::OWNER,
        'DELETE bank-statements/{bankStatement}' => Permissions::OWNER,

        'GET gst-statements' => 'gst_reports.view', 'POST gst-statements' => 'gst_reports.edit', 'DELETE gst-statements/{gstStatement}' => 'gst_reports.edit',

        'GET eway-bills' => 'eway.view', 'GET eway-bills/pending' => 'eway.view', 'POST eway-bills' => 'eway.create', 'POST eway-bills/file' => 'eway.create',
        'POST eway-bills/{ewayBill}/number' => 'eway.create', 'POST eway-bills/{ewayBill}/cancel' => 'eway.delete', 'GET eway-bills/{ewayBill}/pdf' => 'eway.view',
        'GET e-invoices' => 'eway.view', 'GET e-invoices/pending' => 'eway.view', 'POST e-invoices' => 'eway.create', 'POST e-invoices/file' => 'eway.create',
        'POST e-invoices/import' => 'eway.create', 'POST e-invoices/{eInvoice}/cancel' => 'eway.delete',
    ];

    public static function of(Request $request): string
    {
        $route = $request->route();

        return $route instanceof Route ? self::ofRoute($route, $request->method() === 'HEAD' ? 'GET' : $request->method()) ?? Permissions::OWNER : Permissions::OWNER;
    }

    /** Null when nobody has decided who may use this route. */
    public static function ofRoute(Route $route, string $method): ?string
    {
        $path = ltrim(substr($route->uri(), strlen(self::PREFIX)), '/');
        if ($method === 'PATCH') {
            $method = 'PUT';
        }

        return self::ROUTES[$method.' '.$path] ?? match (true) {
            $path === 'reports/{key}' => Permissions::report((string) $route->parameter('key')),
            isset($route->defaults['type']) => self::voucher(VoucherType::from($route->defaults['type']), $method, $path),
            // The combined list shows only the types the role may see (VoucherController::index).
            $path === 'vouchers' => Permissions::ANY,
            str_starts_with($path, 'vouchers/{voucher}') => self::ofVoucher(self::record($route, 'voucher', Voucher::class), $method, $path),
            $path === 'share-links/{sharedLink}' => self::ofVoucher(self::record($route, 'sharedLink', SharedLink::class)?->voucher()->first(), 'GET', $path),
            str_contains($path, '/{ledger}') => self::ledger($route, $method, $path),
            default => null,
        };
    }

    private static function voucher(VoucherType $type, string $method, string $path): ?string
    {
        $area = Permissions::voucherArea($type);

        return match (true) {
            // Sharing a bill, or reminding the customer of it on WhatsApp (module 33), is open to whoever may see it.
            $method === 'GET' || str_ends_with($path, '/share-link') || str_ends_with($path, '/whatsapp-reminder') => $area.'.view',
            $method === 'DELETE' || str_ends_with($path, '/cancel') => $area.'.delete',
            $method === 'PUT' => $area.'.edit',
            str_ends_with($path, '/calculate') => $area.'.create|'.$area.'.edit',
            $method === 'POST' && (! str_contains($path, '/') || str_ends_with($path, '/duplicate')) => $area.'.create',
            default => null,
        };
    }

    private static function ofVoucher(?Voucher $voucher, string $method, string $path): ?string
    {
        return $voucher === null ? Permissions::OWNER : self::voucher($voucher->voucher_type, $method, $path);
    }

    /** clients/{ledger}, suppliers/{ledger} and ledgers/{ledger}: a party keeps its own area whichever way it is reached. */
    private static function ledger(Route $route, string $method, string $path): ?string
    {
        $area = Permissions::partyArea(self::record($route, 'ledger', Ledger::class)?->party_type);

        return match (true) {
            $method === 'PUT' => $area.'.edit',
            $method === 'DELETE' => $area.'.delete',
            $method !== 'GET' => null,
            str_ends_with($path, '/statement') => $area.'.view|books.view',
            // Shown while a receipt, payment or note is entered against bills.
            str_ends_with($path, '/outstanding-bills'), str_ends_with($path, '/outstanding') => $area.'.view|outstanding.view|receipts.create|receipts.edit|payments.create|payments.edit|journals.create|journals.edit',
            str_ends_with($path, '/balance') => $area.'.view|books.view|receipts.create|receipts.edit|payments.create|payments.edit',
            str_ends_with($path, '}') => $area.'.view|lookup',
            default => $area.'.view',
        };
    }

    /**
     * @template T of \Illuminate\Database\Eloquent\Model
     *
     * @param  class-string<T>  $class
     * @return T|null the record of the route, whether or not Laravel has already looked it up
     */
    private static function record(Route $route, string $name, string $class): mixed
    {
        $value = $route->hasParameters() ? $route->parameter($name) : null;
        if ($value instanceof $class) {
            return $value;
        }

        return is_numeric($value) ? $class::query()->find((int) $value) : null;
    }
}
