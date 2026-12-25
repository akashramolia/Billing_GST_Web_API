<?php

declare(strict_types=1);

namespace App\Domain\Gst\Portal;

use App\Domain\Exceptions\DomainException;
use Carbon\CarbonImmutable;

/**
 * The portal's answer to an e-invoice: IRN, acknowledgement and the signed QR code. The QR code is a signed text (JWT) that
 * says which bill it belongs to; its signature is the portal's and is not checked here, the content is matched to the bill.
 */
final readonly class EInvoiceAnswer
{
    public function __construct(
        public string $irn,
        public ?string $ackNo,
        public CarbonImmutable $ackAt,
        public ?string $signedQr,
        public ?string $sellerGstin,
        public ?string $docType,
        public ?string $docNo,
        public ?string $total,
    ) {}

    /** Every e-invoice in the JSON file downloaded from the portal. @return list<self> */
    public static function fromFile(string $json): array
    {
        $data = json_decode($json, true);
        $out = [];
        if (is_array($data)) {
            self::collect($data, $out);
        }

        return $out !== [] ? $out : throw new DomainException('No e-invoice was found in this file. Upload the JSON file that the e-invoice portal gives after the upload.', 'NOT_AN_EINVOICE_FILE');
    }

    /** @param array<mixed> $data @param list<self> $out */
    private static function collect(array $data, array &$out): void
    {
        if (is_string($data['Irn'] ?? null)) {
            $out[] = self::make($data['Irn'], self::text($data['AckNo'] ?? null), self::text($data['AckDt'] ?? null), self::text($data['SignedQRCode'] ?? null));

            return;
        }
        foreach ($data as $part) {
            if (is_string($part) && str_contains($part, '"Irn"')) {
                $part = json_decode($part, true);
            }
            if (is_array($part)) {
                self::collect($part, $out);
            }
        }
    }

    public static function make(string $irn, ?string $ackNo, ?string $ackAt, ?string $signedQr): self
    {
        $qr = $signedQr === null ? [] : self::payload($signedQr);
        $irn = strtolower(trim($irn !== '' ? $irn : (self::text($qr['Irn'] ?? null) ?? '')));
        if (! preg_match('/^[0-9a-f]{64}$/', $irn)) {
            self::refuse('irn', 'The IRN has 64 letters and digits. Copy it from the e-invoice portal.');
        }
        if (isset($qr['Irn']) && strtolower((string) $qr['Irn']) !== $irn) {
            self::refuse('signed_qr', 'The QR code belongs to another IRN.');
        }
        try {
            $at = CarbonImmutable::parse($ackAt ?? self::text($qr['IrnDt'] ?? null) ?? 'now');
        } catch (\Exception) {
            self::refuse('ack_at', 'Enter the date and time of the acknowledgement.');
        }

        return new self($irn, $ackNo, $at, $signedQr, self::text($qr['SellerGstin'] ?? null), self::text($qr['DocTyp'] ?? null), self::text($qr['DocNo'] ?? null), self::text($qr['TotInvVal'] ?? null));
    }

    /** @return array<string, mixed> */
    private static function payload(string $jwt): array
    {
        $parts = explode('.', $jwt);
        $body = count($parts) === 3 ? json_decode((string) base64_decode(strtr($parts[1], '-_', '+/')), true, flags: JSON_BIGINT_AS_STRING) : null;
        $data = is_array($body) ? $body['data'] ?? $body : null;
        $data = is_string($data) ? json_decode($data, true) : $data;

        return is_array($data) && isset($data['Irn']) ? $data : self::refuse('signed_qr', 'This is not the signed QR code of the e-invoice portal.');
    }

    private static function text(mixed $value): ?string
    {
        $text = is_scalar($value) ? trim((string) $value) : '';

        return $text === '' ? null : $text;
    }

    private static function refuse(string $field, string $message): never
    {
        throw new DomainException($message, 'VALIDATION_FAILED', [$field => [$message]]);
    }
}
