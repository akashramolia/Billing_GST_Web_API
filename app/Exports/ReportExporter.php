<?php

declare(strict_types=1);

namespace App\Exports;

use App\Domain\Reports\PortalFileReport;
use App\Domain\Reports\Report;
use App\Models\Company;
use App\Pdf\LedgerPdf;
use Barryvdh\DomPDF\Facade\Pdf;
use Dompdf\Canvas;
use Dompdf\FontMetrics;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** PDF / XLSX download for any report (web panel and API). Same rows and totals as the screen; the header names any party/ledger filter. */
final class ReportExporter
{
    /**
     * @param  list<array<string, mixed>>  $rows
     * @param  array<string, mixed>  $meta
     * @param  bool  $inline  PDF opens in the browser (Print button) instead of downloading
     */
    public function download(Company $company, array $rows, array $meta, string $format, bool $inline = false): Response
    {
        $name = Str::slug($company->name.' '.$meta['title'].' '.($meta['filters']['from'] ?? '').' '.($meta['filters']['to'] ?? ''));
        if ($format === 'xlsx') {
            $book = ! empty($meta['statement'])
                ? (new StatementSpreadsheet)->build($company, $meta)
                : (new ReportSpreadsheet)->build($company, $rows, $meta);

            return new StreamedResponse(function () use ($book): void {
                (new Xlsx($book))->save('php://output');
            }, 200, [
                'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                'Content-Disposition' => 'attachment; filename="'.$name.'.xlsx"',
                'Cache-Control' => 'max-age=0',
            ]);
        }

        return $this->pdf($company, $rows, $meta)->{$inline ? 'stream' : 'download'}($name.'.pdf');
    }

    /** The file of a GST return for the GST portal. @param array<string, mixed> $filters */
    public function portalFile(Report $report, array $filters): Response
    {
        abort_unless($report instanceof PortalFileReport, 404);
        $file = $report->portalFile($filters);

        return new Response($file['json'], 200, ['Content-Type' => 'application/json', 'Content-Disposition' => 'attachment; filename="'.$file['name'].'"']);
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @param  array<string, mixed>  $meta
     */
    public function pdf(Company $company, array $rows, array $meta): \Barryvdh\DomPDF\PDF
    {
        // A ledger book of one ledger can print in the Traditional or Memo style layout (T-281).
        if (($meta['key'] ?? null) === 'ledger' && ! empty($meta['filters']['ledger_id'])) {
            $style = LedgerPdf::styleFor($company, $meta['filters']['style'] ?? null);
            if ($style !== 'standard') {
                return app(LedgerPdf::class)->render($company, $rows, $meta, $style);
            }
        }
        $landscape = count($meta['columns']) > 6;
        if (! empty($meta['statement'])) {
            // Tally / Miracle T statement (T-142); the vertical layout is a single column.
            $landscape = false;
        }
        $pdf = Pdf::loadView(! empty($meta['statement']) ? 'pdf.reports.statement' : 'pdf.reports.generic', [
            'company' => $company,
            'rows' => $rows,
            'meta' => $meta,
            'logo' => $this->logo($company),
            'address' => self::address($company),
        ])->setPaper('a4', $landscape ? 'landscape' : 'portrait');

        // Footer on every page: generated time + "Page x of y", and "Continued on next page" on all but the last
        // (dompdf fills the page numbers after layout). The header repeats through the table's <thead> (T-214).
        $pdf->render();
        $canvas = $pdf->getDomPDF()->getCanvas();
        $metrics = $pdf->getDomPDF()->getFontMetrics();
        $font = $metrics->getFont('DejaVu Sans');
        $w = $canvas->get_width();
        $h = $canvas->get_height();
        $grey = [0.39, 0.45, 0.55];
        $canvas->page_text(34, $h - 24, 'Generated '.now()->format('d-m-Y H:i').' · Aristo: Billing & GST', $font, 7, $grey);
        $canvas->page_text($w - 90, $h - 24, 'Page {PAGE_NUM} of {PAGE_COUNT}', $font, 7, $grey);
        $canvas->page_script(function (int $page, int $count, Canvas $c, FontMetrics $fm) use ($font, $w, $h, $grey): void {
            if ($page < $count) {
                $more = 'Continued on next page…';
                $c->text(($w - $fm->getTextWidth($more, $font, 7)) / 2, $h - 24, $more, $font, 7, $grey);
            }
        });

        return $pdf;
    }

    public static function address(Company $company): string
    {
        $state = $company->state;
        $parts = array_filter([
            $company->address,
            $company->city,
            $state ? $state->name.($company->pincode ? ' '.$company->pincode : '') : $company->pincode,
        ], fn ($p) => $p !== null && trim((string) $p) !== '');

        return implode(', ', array_map(fn ($p) => trim(preg_replace('/\s+/', ' ', (string) $p) ?? ''), $parts));
    }

    private function logo(Company $company): ?string
    {
        $path = $company->logo_path;
        if (! $path || ! Storage::disk('local')->exists($path)) {
            return null;
        }

        return 'data:image/png;base64,'.base64_encode((string) Storage::disk('local')->get($path));
    }
}
