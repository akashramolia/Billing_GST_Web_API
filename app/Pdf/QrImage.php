<?php

declare(strict_types=1);

namespace App\Pdf;

use chillerlan\QRCode\Common\EccLevel;
use chillerlan\QRCode\Output\QROutputInterface;
use chillerlan\QRCode\QRCode;
use chillerlan\QRCode\QROptions;

/** Any text as a QR code image for a PDF. */
final class QrImage
{
    /** PNG data URI; the lowest error correction keeps the code coarse enough for a small print. */
    public static function dataUri(string $text, int $scale = 8): string
    {
        return (new QRCode(new QROptions([
            'outputType' => QROutputInterface::GDIMAGE_PNG,
            'eccLevel' => EccLevel::L,
            'scale' => $scale,
            'quietzoneSize' => 2,
            'outputBase64' => true,
        ])))->render($text);
    }
}
