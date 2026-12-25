<?php

declare(strict_types=1);

namespace App\Domain\Saas;

use App\Domain\Access\Access;
use App\Domain\Import\BooksXmlImporter;
use App\Domain\Import\FlipkartImporter;
use App\Domain\Import\MeeshoImporter;
use App\Domain\Import\SalesXmlImporter;
use App\Models\Import;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;

/**
 * Features a plan can include (module 32). Everything that is not in this list is in every plan.
 * The plan form, the Plans page, the menus, the pages and the API all read it.
 */
final class Features
{
    /** Feature => label. The key goes to the app too (`unavailable`), so never rename one. */
    public const ALL = [
        'eway_bill' => 'E-way bills',
        'gst_lookup' => 'Fetch details from a GST number',
        'purchase_pdf' => 'Purchase bill from the supplier\'s PDF',
        'xml_transfer' => 'XML import and export',
        'e_invoice' => 'E-invoices',
        'gst_matching' => 'GSTR-2A and GSTR-2B matching',
        'online_sales' => 'Meesho and Flipkart import',
        'tally_sync' => 'Tally sync',
    ];

    /** Reports that belong to a feature; the others are in every plan. */
    private const REPORTS = ['eway-bill-register' => 'eway_bill', 'e-invoice-register' => 'e_invoice', 'gstr-2a' => 'gst_matching', 'gstr-2b' => 'gst_matching'];

    private const IMPORTS = [
        SalesXmlImporter::TYPE => 'xml_transfer', BooksXmlImporter::TYPE => 'xml_transfer',
        MeeshoImporter::TYPE => 'online_sales', FlipkartImporter::TYPE => 'online_sales',
    ];

    /** Start of the path after /companies/{company}/ => feature. */
    private const ROUTES = [
        'eway-bills' => 'eway_bill', 'e-invoices' => 'e_invoice', 'purchases/from-pdf' => 'purchase_pdf', 'gst-statements' => 'gst_matching',
        'exports/tally-sales' => 'xml_transfer', 'exports/books-xml' => 'xml_transfer',
    ];

    private const PORTALS = ['eway' => 'eway_bill', 'einvoice' => 'e_invoice'];

    /**
     * Portal logins (PortalLogin::SERVICES) of the features this account has.
     *
     * @return list<string>
     */
    public static function portals(): array
    {
        return array_keys(array_filter(self::PORTALS, Access::has(...)));
    }

    public static function report(string $key): ?string
    {
        return self::REPORTS[$key] ?? null;
    }

    /** Feature a company API route belongs to; null when it is in every plan. */
    public static function ofRequest(Request $request): ?string
    {
        $route = $request->route();
        if (! $route instanceof Route) {
            return null;
        }
        $path = (string) preg_replace('#^.*?companies/\{company\}/?#', '', $route->uri());
        foreach (self::ROUTES as $start => $feature) {
            if ($path === $start || str_starts_with($path, $start.'/')) {
                return $feature;
            }
        }

        return match (true) {
            $path === 'reports/{key}' => self::report((string) $route->parameter('key')),
            $path === 'portal-logins/{service}' => self::PORTALS[(string) $route->parameter('service')] ?? null,
            $path === 'imports' => self::IMPORTS[(string) $request->string('type')] ?? null,
            $path === 'imports/{import}/commit' => self::IMPORTS[self::importType($route->parameter('import'))] ?? null,
            default => null,
        };
    }

    private static function importType(mixed $import): string
    {
        $import = $import instanceof Import ? $import : (is_numeric($import) ? Import::query()->find((int) $import) : null);

        return $import instanceof Import ? $import->type : '';
    }
}
