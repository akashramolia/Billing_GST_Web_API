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
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;

/**
 * "Scan to pay" QR of one sales bill, with the bill total filled in for the payment app (T-223).
 *
 * The payee comes from the QR image uploaded in Settings → Invoice, else from the company's UPI ID.
 */
final class UpiQr
{
    /** Longest side an uploaded image is read at; phone photos are larger than the reader needs. */
    private const READ_SIZES = [1000, 500];

    /** PNG data URI, or null when the bill has no payable amount or the payee is not known. */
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
        if ($voucher->isCancelled() || ! $amount->isPositive()) {
            return null;
        }
        $payee = $this->payee($company);
        if ($payee === null) {
            return null;
        }

        $note = trim((string) preg_replace('/[^A-Za-z0-9]+/', '-', (string) $voucher->voucher_number), '-');
        $params = array_filter([
            'pa' => $payee['pa'],
            'pn' => mb_substr($payee['pn'] ?: $company->name, 0, 40),
            'mc' => $payee['mc'],
            'tr' => $payee['tr'],
            'am' => Money::str($amount),
            'cu' => 'INR',
            'tn' => 'Bill '.$note,
        ], fn (string $v) => $v !== '');

        // Some payment apps do not decode %40, so the @ of the UPI ID stays as it is.
        return 'upi://pay?'.str_replace('%40', '@', http_build_query($params, '', '&', PHP_QUERY_RFC3986));
    }

    /** @return array{pa: string, pn: string, mc: string, tr: string}|null */
    private function payee(Company $company): ?array
    {
        return $this->uploadedPayee($company->invoice_qr_path) ?? self::payeeOf((string) $company->setting('upi_id'));
    }

    /**
     * Payee inside the uploaded QR image. Every upload gets a new file name, so the answer is kept by path.
     *
     * @return array{pa: string, pn: string, mc: string, tr: string}|null
     */
    private function uploadedPayee(?string $path): ?array
    {
        if (! $path || ! Storage::disk('local')->exists($path)) {
            return null;
        }
        $text = Cache::rememberForever('invoice-qr-text:'.$path, fn (): string => self::read((string) Storage::disk('local')->get($path)));

        return self::parse($text);
    }

    /** Text of the QR code in an image; '' when none can be read. */
    public static function read(string $image): string
    {
        $source = @imagecreatefromstring($image);
        if ($source === false) {
            return '';
        }
        $w = imagesx($source);
        $h = imagesy($source);
        foreach (self::READ_SIZES as $max) {
            $ratio = min(1, $max / max($w, $h));
            $nw = max(1, (int) round($w * $ratio));
            $nh = max(1, (int) round($h * $ratio));
            // White behind transparent images, which would otherwise read as all black.
            $flat = imagecreatetruecolor($nw, $nh);
            imagefill($flat, 0, 0, (int) imagecolorallocate($flat, 255, 255, 255));
            imagecopyresampled($flat, $source, 0, 0, 0, 0, $nw, $nh, $w, $h);
            ob_start();
            imagepng($flat);
            $png = (string) ob_get_clean();
            try {
                return (string) (new QRCode)->readFromBlob($png);
            } catch (\Throwable) {
                // Not found at this size; try the next one.
            }
        }

        return '';
    }

    /**
     * Payee from the text of a UPI link QR or a Bharat QR (EMV: tag 26 holds the UPI ID, 27 the reference, 54 an amount).
     *
     * A business QR can carry a fixed reference (tr) that its bank expects on every payment, so it is kept. When the
     * uploaded QR has an amount, its reference belongs to that one payment and is dropped.
     *
     * @return array{pa: string, pn: string, mc: string, tr: string}|null
     */
    public static function parse(string $text): ?array
    {
        if (preg_match('~^upi://pay/?\?(.+)$~is', trim($text), $m)) {
            parse_str($m[1], $q);
            $q = array_map(fn ($v) => is_string($v) ? $v : '', array_change_key_case($q));

            return self::payeeOf($q['pa'] ?? '', $q['pn'] ?? '', $q['mc'] ?? '', empty($q['am']) ? $q['tr'] ?? '' : '');
        }
        if (str_starts_with($text, '000201')) {
            $tags = self::tlv($text);

            $ref = empty($tags['54']) ? self::tlv($tags['27'] ?? '')['01'] ?? '' : '';

            return self::payeeOf(self::tlv($tags['26'] ?? '')['01'] ?? '', $tags['59'] ?? '', $tags['52'] ?? '', $ref);
        }

        return null;
    }

    /** @return array{pa: string, pn: string, mc: string, tr: string}|null */
    private static function payeeOf(string $upiId, string $name = '', string $category = '', string $ref = ''): ?array
    {
        $upiId = trim($upiId);
        if (! preg_match('/^[A-Za-z0-9._-]{2,}@[A-Za-z0-9.-]{2,}$/', $upiId)) {
            return null;
        }

        return [
            'pa' => $upiId,
            'pn' => trim($name),
            'mc' => preg_match('/^\d{4}$/', $category) ? $category : '',
            'tr' => preg_match('/^[A-Za-z0-9._-]{1,35}$/', $ref) ? $ref : '',
        ];
    }

    /** Two-digit tag, two-digit length, value. @return array<array-key, string> */
    private static function tlv(string $text): array
    {
        $tags = [];
        for ($i = 0; $i + 4 <= strlen($text);) {
            $len = (int) substr($text, $i + 2, 2);
            $tags[substr($text, $i, 2)] = substr($text, $i + 4, $len);
            $i += 4 + $len;
        }

        return $tags;
    }
}
