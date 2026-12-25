<?php

declare(strict_types=1);

namespace App\Pdf;

use App\Domain\Gst\Portal\EwayBillFile;
use App\Domain\Gst\Portal\PortalDocument;
use App\Models\Company;
use App\Models\EwayBill;
use App\Support\Money;
use Barryvdh\DomPDF\Facade\Pdf;
use Barryvdh\DomPDF\PDF as LaravelPdf;

/** One-page print of an e-way bill for the driver (module 28). */
final class EwayBillPdf
{
    public function render(Company $company, EwayBill $bill): LaravelPdf
    {
        $bill->loadMissing(array_map(fn (string $r): string => 'voucher.'.$r, PortalDocument::RELATIONS));
        $company->loadMissing('state');
        $v = $bill->voucher;
        $us = ['name' => $company->name, 'gstin' => $company->gstin, 'address' => implode(', ', array_filter([$company->address, $company->city, $company->state?->name, $company->pincode]))];
        $them = ['name' => $v->billing_name ?? $v->party?->name, 'gstin' => $v->billing_gstin ?: $v->party->gstin ?? 'Unregistered',
            'address' => implode(', ', array_filter([$v->billing_address ?: $v->party?->address, $v->party?->city, $v->party?->state?->name, $v->party?->pincode]))];
        [$from, $to] = EwayBillFile::isInward($v) ? [$them, $us] : [$us, $them];

        return Pdf::loadView('pdf.eway-bill', [
            'e' => $bill, 'v' => $v, 'from' => $from, 'to' => $to, 'inward' => EwayBillFile::isInward($v), 'docNo' => EwayBillFile::docNumber($v),
            'items' => $v->items->reject(fn ($i): bool => $i->isOtherCharge($v)), 'm' => fn ($x): string => Money::format($x),
            // The same text the portal prints: number, GSTIN of the maker, date.
            'qr' => QrImage::dataUri($bill->number.'/'.$company->gstin.'/'.$bill->generated_at?->format('d/m/Y h:i:s A'), 5),
        ])->setPaper('a4');
    }
}
