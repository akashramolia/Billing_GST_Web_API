<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Crypt;

/**
 * One platform-wide setting, set by the super admin and not tied to a company. Values are
 * encrypted, because some are API keys: they live here so the server .env never has to change.
 *
 * @property string $key
 * @property string|null $value
 */
class PlatformSetting extends Model
{
    protected $primaryKey = 'key';

    protected $keyType = 'string';

    public $incrementing = false;

    protected $fillable = ['key', 'value'];

    protected $hidden = ['value'];

    public static function read(string $key): ?string
    {
        $value = self::query()->find($key)?->value;
        if ($value === null) {
            return null;
        }
        try {
            return Crypt::decryptString($value);
        } catch (DecryptException) {
            return null; // Saved under another APP_KEY: treat as not set.
        }
    }

    public static function store(string $key, ?string $value): void
    {
        self::query()->updateOrCreate(['key' => $key], ['value' => $value === null || $value === '' ? null : Crypt::encryptString($value)]);
    }
}
