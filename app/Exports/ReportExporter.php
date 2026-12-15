<?php

declare(strict_types=1);

namespace App\Exports;

use App\Models\Company;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Support\Str;
use Maatwebsite\Excel\Facades\Excel;
use Symfony\Component\HttpFoundation\Response;

final class ReportExporter
{
    /**
     * @param  list<array<string, mixed>>  $rows
     * @param  array<string, mixed>  $meta
     */
    public function download(Company $company, array $rows, array $meta, string $format): Response
    {
        $name = Str::slug($company->name.' '.$meta['title'].' '.($meta['filters']['from'] ?? '').' '.($meta['filters']['to'] ?? ''));
        if ($format === 'xlsx') {
            return Excel::download(new ReportExport($rows, $meta), $name.'.xlsx');
        }
        $landscape = count($meta['columns']) > 7;

        return Pdf::loadView('pdf.reports.generic', ['company' => $company, 'rows' => $rows, 'meta' => $meta])
            ->setPaper('a4', $landscape ? 'landscape' : 'portrait')
            ->download($name.'.pdf');
    }
}
