<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Domain\Access\Access;
use App\Domain\Access\Permissions;
use App\Domain\Reports\Dashboard;
use App\Domain\Reports\ReportRegistry;
use App\Exports\ReportExporter;
use App\Http\Controllers\Controller;
use App\Http\Resources\ApiResponse;
use App\Models\Company;
use App\Models\FinancialYear;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class ReportController extends Controller
{
    public function index(): Response
    {
        return ApiResponse::data(collect(ReportRegistry::catalogue())->filter(fn ($title, $key) => Access::can(Permissions::report($key)))->map(fn ($title, $key) => ['key' => $key, 'title' => $title])->values()->all());
    }

    public function show(Request $request, Company $company, string $key, ReportExporter $exporter): Response
    {
        $filters = $request->validate([
            'from' => ['nullable', 'date'], 'to' => ['nullable', 'date'], 'as_of' => ['nullable', 'date'],
            'fy' => ['nullable', 'string', 'max:9'], 'financial_year_id' => ['nullable', 'integer'],
            'group_by' => ['nullable', 'in:none,date,day,month,year,party'], 'view' => ['nullable', 'in:ledger,group'],
            'party_id' => ['nullable', 'integer'], 'product_id' => ['nullable', 'integer'], 'category_id' => ['nullable', 'integer'],
            'ledger_id' => ['nullable', 'integer'], 'group_id' => ['nullable', 'integer'], 'voucher_type' => ['nullable', 'string'],
            'side' => ['nullable', 'in:output,input'], 'net_of_notes' => ['nullable', 'boolean'], 'low_stock' => ['nullable', 'boolean'],
            'include_cancelled' => ['nullable', 'boolean'], 'export' => ['nullable', 'in:pdf,xlsx,json'],
            ...ReportRegistry::statementRules(), ...ReportRegistry::returnRules(),
        ]);
        $report = ReportRegistry::make($key);
        if (($filters['export'] ?? null) === 'json') {
            return $exporter->portalFile($report, $filters);
        }
        [$rows, $meta] = $report->run($filters);

        if (! empty($filters['export'])) {
            return $exporter->download($company, $rows, $meta, $filters['export']);
        }

        return ApiResponse::data($rows, $meta);
    }

    public function dashboard(Request $request, Company $company, Dashboard $dashboard): Response
    {
        $fy = $request->filled('fy')
            ? FinancialYear::query()->where('label', $request->string('fy')->toString())->firstOrFail()
            : (FinancialYear::query()->where('start_date', '<=', now()->toDateString())->where('end_date', '>=', now()->toDateString())->first()
                ?? FinancialYear::query()->orderByDesc('start_date')->firstOrFail());

        return ApiResponse::data($dashboard->build($fy->start_date->toDateString(), $fy->end_date->toDateString()), ['fy' => $fy->label]);
    }
}
