<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class FinancialYear extends Model
{
    use BelongsToCompany;

    protected $fillable = ['label', 'start_date', 'end_date', 'is_locked'];

    protected function casts(): array
    {
        return ['start_date' => 'date', 'end_date' => 'date', 'is_locked' => 'boolean'];
    }

    /** @return HasMany<Voucher, $this> */
    public function vouchers(): HasMany
    {
        return $this->hasMany(Voucher::class);
    }

    public function contains(CarbonInterface|string $date): bool
    {
        $d = $date instanceof CarbonInterface ? $date->toDateString() : (string) $date;

        return $d >= $this->start_date->toDateString() && $d <= $this->end_date->toDateString();
    }

    /** Label like 2026-27 for the FY that contains the date. */
    public static function labelFor(CarbonInterface $date): string
    {
        $startYear = $date->month >= 4 ? $date->year : $date->year - 1;

        return $startYear.'-'.substr((string) ($startYear + 1), -2);
    }
}
