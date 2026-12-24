<?php

declare(strict_types=1);

namespace App\Domain\Gst\Lookup;

/** Outside services that return a business's public GST registration details (T-222). */
enum GstinProvider: string
{
    case Jamku = 'jamku';
    case GstinApi = 'gstinapi';

    public function label(): string
    {
        return match ($this) {
            self::Jamku => 'Jamku via RapidAPI (free, 1,000 lookups a day)',
            self::GstinApi => 'gstinapi.in (75 free lookups, then paid)',
        };
    }

    /** Page where the platform admin gets the API key. */
    public function signupUrl(): string
    {
        return match ($this) {
            self::Jamku => 'https://rapidapi.com/adarshmadrecha/api/gst-return-status',
            self::GstinApi => 'https://www.gstinapi.in/',
        };
    }

    public function url(string $gstin): string
    {
        return match ($this) {
            self::Jamku => 'https://gst-return-status.p.rapidapi.com/free/gstin/'.$gstin,
            self::GstinApi => 'https://www.gstinapi.in/v1/gstin/'.$gstin.'?include=profile',
        };
    }

    /** @return array<string, string> */
    public function headers(string $apiKey): array
    {
        return match ($this) {
            self::Jamku => ['x-rapidapi-key' => $apiKey, 'x-rapidapi-host' => 'gst-return-status.p.rapidapi.com', 'content-type' => 'application/json'],
            self::GstinApi => ['x-api-key' => $apiKey],
        };
    }

    /** @return array<string, string> */
    public static function options(): array
    {
        return array_column(array_map(fn (self $p) => [$p->value, $p->label()], self::cases()), 1, 0);
    }
}
