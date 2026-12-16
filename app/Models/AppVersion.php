<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * A released mobile app version (T-123). Marking a version update_required blocks it:
 * the version check says so and every API call from it gets 426 UPDATE_REQUIRED.
 *
 * @property string $platform
 * @property string $version
 * @property bool $update_required
 * @property string|null $store_url
 * @property string|null $message
 */
class AppVersion extends Model
{
    public const PLATFORMS = ['android' => 'Android', 'ios' => 'iOS'];

    public const DEFAULT_MESSAGE = 'A new version of Aristo: Billing & GST is available. Please update the app to continue.';

    protected $fillable = ['platform', 'version', 'update_required', 'store_url', 'message'];

    protected function casts(): array
    {
        return ['update_required' => 'boolean'];
    }

    /** Version name without a +build suffix, e.g. "1.2.0+7" → "1.2.0". */
    public static function normalize(string $version): string
    {
        return trim(explode('+', $version)[0]);
    }

    /** Highest listed version for the platform that is not blocked. */
    public static function latestFor(string $platform): ?self
    {
        return self::query()->where('platform', $platform)->where('update_required', false)->get()
            ->sort(fn (self $a, self $b) => version_compare($b->version, $a->version))
            ->first();
    }

    public static function storeUrlFor(string $platform, ?self $row = null): ?string
    {
        $latest = self::latestFor($platform);

        return $row?->store_url ?: $latest?->store_url ?: config('billing.app.store_urls.'.$platform);
    }

    /** @return array{update_required: bool, latest_version: string|null, store_url: string|null, message: string|null} */
    public static function check(string $platform, string $version): array
    {
        $row = self::query()->where('platform', $platform)->where('version', self::normalize($version))->first();
        $required = $row !== null && $row->update_required;

        return [
            'update_required' => $required,
            'latest_version' => self::latestFor($platform)?->version,
            'store_url' => self::storeUrlFor($platform, $row),
            'message' => $required ? ($row->message ?: self::DEFAULT_MESSAGE) : null,
        ];
    }
}
