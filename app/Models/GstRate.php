<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use App\Support\Money;
use Illuminate\Database\Eloquent\Model;

/** A GST rate of a company (T-246). "18.00" is stored; option keys in forms are "18". */
class GstRate extends Model
{
    use BelongsToCompany;

    protected $fillable = ['rate', 'name', 'is_active'];

    protected $attributes = ['is_active' => true];

    protected function casts(): array
    {
        return ['rate' => 'decimal:2', 'is_active' => 'boolean'];
    }

    /** "18.00" → "18", "0.25" stays. */
    public static function short(string $rate): string
    {
        return rtrim(rtrim(Money::str($rate), '0'), '.');
    }

    /**
     * Rates to offer in a form: the active ones, and the one already chosen.
     *
     * @return array<string, string>
     */
    public static function options(mixed $chosen = null, string $suffix = '%'): array
    {
        $rates = self::query()->where(fn ($q) => $q->where('is_active', true)->when(is_numeric($chosen), fn ($q) => $q->orWhere('rate', $chosen)))->orderBy('rate')->pluck('rate');

        return $rates->mapWithKeys(fn ($r): array => [self::short((string) $r) => self::short((string) $r).$suffix])->all();
    }
}
