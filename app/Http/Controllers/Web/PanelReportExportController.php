<?php

declare(strict_types=1);

namespace App\Http\Controllers\Web;

use App\Domain\Access\Access;
use App\Domain\Access\Permissions;
use App\Domain\Reports\ReportRegistry;
use App\Exports\ReportExporter;
use App\Http\Controllers\Controller;
use App\Models\Company;
use Filament\Facades\Filament;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Web panel report export (PDF / XLSX, and the portal file of a GST return). */
final class PanelReportExportController extends Controller
{
    public function __invoke(Request $request, ReportExporter $exporter): Response
    {
        $company = Filament::getTenant();
        abort_unless($company instanceof Company, 404);
        abort_unless(Access::can(Permissions::report((string) $request->route('key'))), 403);
        $filters = $request->validate([
            'from' => ['nullable', 'date'], 'to' => ['nullable', 'date'], 'group_by' => ['nullable', 'in:none,date,day,month,year,party'],
            'party_id' => ['nullable', 'integer'], 'product_id' => ['nullable', 'integer'], 'category_id' => ['nullable', 'integer'],
            'ledger_id' => ['nullable', 'integer'], 'group_id' => ['nullable', 'integer'], 'financial_year_id' => ['nullable', 'integer'],
            'inline' => ['nullable', 'boolean'], ...ReportRegistry::statementRules(), ...ReportRegistry::returnRules(),
        ]);
        unset($filters['inline']);
        $format = $request->route('format');
        abort_unless(in_array($format, ['pdf', 'xlsx', 'json'], true), 404);
        $report = ReportRegistry::make((string) $request->route('key'));
        if ($format === 'json') {
            return $exporter->portalFile($report, $filters);
        }
        [$rows, $meta] = $report->run($filters);

        return $exporter->download($company, $rows, $meta, $format, $request->boolean('inline'));
    }
}
