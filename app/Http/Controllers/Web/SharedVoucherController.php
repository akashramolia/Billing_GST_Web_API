<?php

declare(strict_types=1);

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Models\SharedLink;
use App\Pdf\VoucherPdf;
use App\Support\Tenancy\CurrentCompany;
use Symfony\Component\HttpFoundation\Response;

/** Public, unauthenticated invoice link (module 19): /billing/s/{token}. */
final class SharedVoucherController extends Controller
{
    public function __invoke(string $token, CurrentCompany $current, VoucherPdf $pdf): Response
    {
        abort_unless(preg_match('/^[A-Za-z0-9]{48}$/', $token) === 1, 404);

        $link = SharedLink::query()->withoutGlobalScope('company')->where('token', $token)->first();
        if ($link === null || ! $link->isValid()) {
            abort(410, 'This link has expired. Please ask the sender for a new one.');
        }

        $company = Company::query()->findOrFail($link->company_id);

        return $current->runAs($company, function () use ($company, $link, $pdf): Response {
            $voucher = $link->voucher()->firstOrFail();
            abort_if($voucher->status->value === 'cancelled', 410, 'This document has been cancelled.');

            $response = $pdf->stream($company, $voucher);
            $response->headers->set('X-Robots-Tag', 'noindex, nofollow');
            $response->headers->set('Cache-Control', 'private, no-store');
            $response->headers->set('Referrer-Policy', 'no-referrer');

            return $response;
        });
    }
}
