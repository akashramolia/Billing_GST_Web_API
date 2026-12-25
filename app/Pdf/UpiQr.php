<?php

declare(strict_types=1);

namespace App\Pdf;

use App\Models\Company;
use App\Models\Voucher;
use App\Support\Money;
use chillerlan\QRCode\Common\EccLevel;
use chillerlan\QRCode\Output\QROutputInterface;
use chillerlan\QRCode\QRCode;
use chillerlan\QRCode\QROptions;

/** "Scan to pay" QR of one sales bill: the company's UPI ID with the bill total filled in (T-223, T-265). */
final class UpiQr
{
    public const UPI_ID_PATTERN = '/^[A-Za-z0-9._-]{2,}@[A-Za-z0-9.-]{2,}$/';

    public const UPI_ID_MESSAGE = 'Enter a UPI ID like name@bank.';

    /** PNG data URI, or null when the bill has no payable amount or the company has no valid UPI ID. */
    public function forVoucher(Company $company, Voucher $voucher): ?string
    {
        $link = $this->link($company, $voucher);
        if ($link === null) {
            return null;
        }

        return (new QRCode(new QROptions([
            'outputType' => QROutputInterface::GDIMAGE_PNG,
            'eccLevel' => EccLevel::L, // fewest modules: the QR prints about 20 mm wide
            'scale' => 8,
            'quietzoneSize' => 2,
            'outputBase64' => true,
        ])))->render($link);
    }

    /** UPI payment link: upi://pay?pa=…&pn=…&am=1180.00&cu=INR&tn=Bill INV-1 */
    public function link(Company $company, Voucher $voucher): ?string
    {
        $amount = Money::of($voucher->grand_total);
        $upiId = trim((string) $company->setting('upi_id'));
        if ($voucher->isCancelled() || ! $amount->isPositive() || ! preg_match(self::UPI_ID_PATTERN, $upiId)) {
            return null;
        }

        $note = trim((string) preg_replace('/[^A-Za-z0-9]+/', '-', (string) $voucher->voucher_number), '-');

        // Some payment apps do not decode %40, so the @ of the UPI ID stays as it is.
        return 'upi://pay?'.str_replace('%40', '@', http_build_query([
            'pa' => $upiId,
            'pn' => mb_substr($company->name, 0, 40),
            'am' => Money::str($amount),
            'cu' => 'INR',
            'tn' => 'Bill '.$note,
        ], '', '&', PHP_QUERY_RFC3986));
    }
}
