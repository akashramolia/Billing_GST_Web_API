<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A locked month (T-227). Written only by App\Domain\Accounting\MonthLockService. */
class MonthLock extends Model
{
    use BelongsToCompany;

    protected $fillable = ['month', 'locked_by'];

    /** @return BelongsTo<User, $this> */
    public function locker(): BelongsTo
    {
        return $this->belongsTo(User::class, 'locked_by');
    }

    /** "December 2026" */
    public function label(): string
    {
        return self::labelOf($this->month);
    }

    public static function labelOf(string $month): string
    {
        return CarbonImmutable::parse($month.'-01')->format('F Y');
    }
}
