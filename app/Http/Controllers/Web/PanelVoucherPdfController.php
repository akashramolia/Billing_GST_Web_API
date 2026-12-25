<?php

declare(strict_types=1);

namespace App\Http\Controllers\Web;

use App\Domain\Access\Access;
use App\Domain\Access\Permissions;
use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Models\Voucher;
use App\Pdf\InvoiceDesigns;
use App\Pdf\VoucherPdf;
use Filament\Facades\Filament;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Web panel: open / print / download a voucher PDF (T-070..T-074). Tenant scoping comes from the panel middleware. */
final class PanelVoucherPdfController extends Controller
{
    public function __invoke(Request $request, VoucherPdf $pdf): Response
    {
        $company = Filament::getTenant();
        abort_unless($company instanceof Company, 404);
        $voucher = Voucher::query()->findOrFail((int) $request->route('voucher'));
        abort_unless(Access::can(Permissions::voucherArea($voucher->voucher_type).'.view'), 403);
        $data = $request->validate(['format' => ['nullable', InvoiceDesigns::rule()], 'copy' => ['nullable', 'in:original,duplicate,triplicate'], 'download' => ['nullable', 'boolean']]);

        return $request->boolean('download')
            ? $pdf->download($company, $voucher, $data['format'] ?? null, $data['copy'] ?? 'original')
            : $pdf->stream($company, $voucher, $data['format'] ?? null, $data['copy'] ?? 'original');
    }
}
