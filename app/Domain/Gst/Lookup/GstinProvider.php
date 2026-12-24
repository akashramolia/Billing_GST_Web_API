<?php

declare(strict_types=1);

namespace App\Domain\Gst\Lookup;

/** Outside services that return a business's public GST registration details (T-222). */
enum GstinProvider: string
{
    case Jamku = 'jamku';
    case GstVerification = 'rapidapi_gst';
    case GstinApi = 'gstinapi';

    private const JAMKU_HOST = 'gst-return-status.p.rapidapi.com';

    private const VERIFICATION_HOST = 'gst-verification-api-get-profile-returns-data.p.rapidapi.com';

    public function label(): string
    {
        return match ($this) {
            self::Jamku => 'GST Return Status on RapidAPI (free, 100 lookups a day)',
            self::GstVerification => 'GST Verification API on RapidAPI (free, 100 lookups a month)',
            self::GstinApi => 'gstinapi.in (75 free lookups, then paid)',
        };
    }

    /** Page where the platform admin gets the API key. */
    public function signupUrl(): string
    {
        return match ($this) {
            self::Jamku => 'https://rapidapi.com/adarshmadrecha/api/gst-return-status',
            self::GstVerification => 'https://rapidapi.com/search/GST%20Verification%20API',
            self::GstinApi => 'https://www.gstinapi.in/',
        };
    }

    /** The service to ask, with the same key, when this one can't answer. */
    public function backup(): ?self
    {
        return $this === self::Jamku ? self::GstVerification : null;
    }

    public function url(string $gstin): string
    {
        return match ($this) {
            self::Jamku => 'https://'.self::JAMKU_HOST.'/api/v2/profile/'.$gstin,
            self::GstVerification => 'https://'.self::VERIFICATION_HOST.'/v1/gstin/'.$gstin.'/details',
            self::GstinApi => 'https://www.gstinapi.in/v1/gstin/'.$gstin.'?include=profile',
        };
    }

    /** @return array<string, string> */
    public function headers(string $apiKey): array
    {
        return match ($this) {
            self::Jamku => ['x-rapidapi-key' => $apiKey, 'x-rapidapi-host' => self::JAMKU_HOST],
            self::GstVerification => ['x-rapidapi-key' => $apiKey, 'x-rapidapi-host' => self::VERIFICATION_HOST],
            self::GstinApi => ['x-api-key' => $apiKey],
        };
    }

    /** @return array<string, string> */
    public static function options(): array
    {
        return array_column(array_map(fn (self $p) => [$p->value, $p->label()], self::cases()), 1, 0);
    }
}
