<?php

declare(strict_types=1);

namespace App\Support;

use App\Domain\Exceptions\DomainException;
use Illuminate\Support\Facades\Storage;

/**
 * Web panel uploads: Filament stores a file under tmp-uploads/ on the local disk and puts that path in the form state.
 * The form state lives in the browser, so a path from it is checked here before it is read, moved or deleted.
 * Without this check a tampered request could point at any file on the private disk (security review, Dec 2026).
 */
final class TmpUpload
{
    public const DIRECTORY = 'tmp-uploads';

    public static function path(mixed $value): string
    {
        if (is_array($value)) {
            $value = count($value) === 1 ? reset($value) : null;
        }
        $path = is_string($value) ? $value : '';
        if (preg_match('#^'.self::DIRECTORY.'/[A-Za-z0-9][A-Za-z0-9._-]{0,200}$#', $path) !== 1
            || str_contains($path, '..')
            || ! Storage::disk('local')->exists($path)) {
            throw new DomainException('Upload failed. Please try again.', 'VALIDATION_FAILED');
        }

        return $path;
    }

    public static function optional(mixed $value): ?string
    {
        return $value === null || $value === '' || $value === [] ? null : self::path($value);
    }
}
