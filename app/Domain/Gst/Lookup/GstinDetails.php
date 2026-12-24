<?php

declare(strict_types=1);

namespace App\Domain\Gst\Lookup;

use App\Domain\Gst\GstinValidator;

/** Public registration details of one GSTIN, in our own field names whichever service answered. */
final readonly class GstinDetails
{
    public function __construct(
        public string $gstin,
        public ?string $legalName,
        public ?string $tradeName,
        public ?string $status,
        public ?string $address,
        public ?string $city,
        public ?string $pincode,
    ) {}

    /** The name customers know the business by: trade name, else legal name. */
    public function name(): ?string
    {
        return $this->tradeName ?? $this->legalName;
    }

    /** False only when the service says the registration is cancelled, suspended or inactive. */
    public function isActive(): bool
    {
        return $this->status === null || strcasecmp($this->status, 'Active') === 0;
    }

    /**
     * Reads a service's answer, or null when it holds no business.
     *
     * @param  array<string, mixed>  $body
     */
    public static function fromResponse(GstinProvider $provider, string $gstin, array $body, ?string $stateName): ?self
    {
        $d = $body['data'] ?? null;
        if (! is_array($d) || ($body['success'] ?? true) === false) {
            return null;
        }
        $legal = self::text($d['legal_name'] ?? $d['legalName'] ?? null, 150);
        $trade = self::text($d['trade_name'] ?? $d['tradeName'] ?? null, 150);
        if ($legal === null && $trade === null) {
            return null;
        }

        // Jamku gives one line of address; the other two give it in parts, under different names.
        [$parts, $lineKeys, $pinKey] = match ($provider) {
            GstinProvider::Jamku => [null, [], 'pincode'],
            GstinProvider::GstVerification => [data_get($d, 'place_of_business_principal.address'), ['door_num', 'floor_num', 'building_name', 'street', 'location'], 'pin_code'],
            GstinProvider::GstinApi => [$d['address_details'] ?? null, ['building_number', 'floor', 'building_name', 'street', 'landmark', 'locality'], 'pincode'],
        };
        $parts = is_array($parts) ? $parts : [];
        $address = self::text($d['address'] ?? $d['principalPlaceOfBusiness'] ?? null);
        [$line, $city, $pincode] = self::splitAddress($address ?? '', $stateName);
        $detailed = self::join(array_map(
            fn (string $k) => self::text($parts[$k] ?? null),
            $lineKeys,
        ));

        return new self(
            gstin: $gstin,
            legalName: $legal,
            tradeName: $trade,
            status: self::text($d['status'] ?? $d['registrationStatus'] ?? null),
            address: self::text($detailed ?: $line, 500),
            city: self::text($parts['city'] ?? null, 100) ?? self::text($parts['district'] ?? null, 100) ?? $city,
            pincode: self::pincode($d['pincode'] ?? null) ?? self::pincode($parts[$pinKey] ?? null) ?? $pincode,
        );
    }

    /**
     * Splits the portal's one-line address ("12, MG Road, Surat, Gujarat, 395001") into the
     * street part, the city and the PIN code. The state is left out: it comes from the GSTIN.
     *
     * @return array{0: string, 1: string|null, 2: string|null}
     */
    private static function splitAddress(string $address, ?string $stateName): array
    {
        $segments = array_values(array_filter(array_map('trim', explode(',', $address)), fn (string $s) => $s !== ''));
        $pincode = null;
        while ($segments !== []) {
            $last = end($segments);
            if (preg_match('/^(?:pin(?:code)?\s*[:-]?\s*)?([1-9]\d{5})$/i', $last, $m)) {
                $pincode ??= $m[1];
            } elseif ($stateName === null || strcasecmp($last, $stateName) !== 0) {
                break;
            }
            array_pop($segments);
        }
        $city = null;
        if (count($segments) > 1 && ! preg_match('/\d/', (string) end($segments))) {
            $city = self::text(array_pop($segments), 100);
            if (count($segments) > 1 && strcasecmp((string) end($segments), (string) $city) === 0) {
                array_pop($segments); // City and district are often the same word.
            }
        }

        return [self::join($segments), $city, $pincode];
    }

    /** @param array<int, string|null> $parts */
    private static function join(array $parts): string
    {
        return implode(', ', array_filter($parts, fn (?string $p) => $p !== null && $p !== ''));
    }

    private static function text(mixed $value, ?int $max = null): ?string
    {
        if (! is_string($value) && ! is_int($value)) {
            return null;
        }
        $text = trim((string) preg_replace('/\s+/u', ' ', (string) $value), " ,\t\n");
        if ($text === '' || in_array(strtoupper($text), ['NA', 'N/A', 'NULL', '-'], true)) {
            return null;
        }

        return $max === null ? $text : rtrim(mb_substr($text, 0, $max));
    }

    private static function pincode(mixed $value): ?string
    {
        $text = self::text($value);

        return $text !== null && preg_match('/^[1-9]\d{5}$/', $text) ? $text : null;
    }

    /** @return array<string, mixed> the API shape (modules/22-rest-api.md) */
    public function toArray(?int $stateId): array
    {
        return [
            'gstin' => $this->gstin,
            'name' => $this->name(),
            'legal_name' => $this->legalName,
            'trade_name' => $this->tradeName,
            'status' => $this->status,
            'is_active' => $this->isActive(),
            'address' => $this->address,
            'city' => $this->city,
            'pincode' => $this->pincode,
            'state_id' => $stateId,
            'pan' => GstinValidator::panFrom($this->gstin),
        ];
    }
}
