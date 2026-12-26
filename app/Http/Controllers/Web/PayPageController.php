<?php

declare(strict_types=1);

namespace App\Http\Controllers\Web;

use App\Domain\WhatsApp\Reminders;
use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Models\SharedLink;
use App\Pdf\UpiQr;
use App\Support\Money;
use App\Support\Tenancy\CurrentCompany;
use Illuminate\Http\Response;

/**
 * Public pay page of one bill (module 33): /billing/pay/{token}, the "Pay now" link of WhatsApp reminders.
 * Shows what is still due with a UPI button and QR for that amount, and links the bill PDF. Same token rules as
 * the share link (module 19): random, expiring, revocable, gone once the bill is cancelled.
 */
final class PayPageController extends Controller
{
    public function __invoke(string $token, CurrentCompany $current, Reminders $reminders, UpiQr $upiQr): Response
    {
        abort_unless(preg_match('/^[A-Za-z0-9]{48}$/', $token) === 1, 404);

        $link = SharedLink::query()->withoutGlobalScope('company')->where('token', $token)->first();
        if ($link === null || ! $link->isValid()) {
            abort(410, 'This link has expired. Please ask the sender for a new one.');
        }
        $company = Company::query()->findOrFail($link->company_id);

        return $current->runAs($company, function () use ($company, $link, $token, $reminders, $upiQr): Response {
            $voucher = $link->voucher()->with('party')->firstOrFail();
            abort_if($voucher->isCancelled(), 410, 'This bill has been cancelled.');

            $pending = $reminders->pending($voucher) ?? Money::of($voucher->grand_total);
            $upi = $upiQr->linkFor($company, $pending, (string) $voucher->voucher_number);

            return response()->view('public.pay', [
                'company' => $company,
                'voucher' => $voucher,
                'pending' => $pending,
                'due' => $reminders->dueDate($voucher),
                'upi' => $upi,
                'qr' => $upi !== null ? $upiQr->image($upi) : null,
                'pdfUrl' => route('share.show', ['token' => $token]),
            ])->withHeaders([
                'X-Robots-Tag' => 'noindex, nofollow',
                'Cache-Control' => 'private, no-store',
                'Referrer-Policy' => 'no-referrer',
            ]);
        });
    }
}
