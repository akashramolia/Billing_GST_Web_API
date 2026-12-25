<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One request the connector makes to Tally: read something ("export") or save one entry ("import").
 *
 * @property array<string, mixed> $request
 */
class TallyTask extends Model
{
    use BelongsToCompany;
    use MassPrunable;

    public const EXPORT = 'export';

    public const IMPORT = 'import';

    public const WAITING = 'waiting';

    public const SENT = 'sent';

    public const DONE = 'done';

    public const FAILED = 'failed';

    protected $guarded = ['id', 'company_id'];

    protected function casts(): array
    {
        return ['request' => 'array', 'sent_at' => 'datetime', 'done_at' => 'datetime'];
    }

    /** @return BelongsTo<TallyConnection, $this> */
    public function connection(): BelongsTo
    {
        return $this->belongsTo(TallyConnection::class, 'connection_id');
    }

    /** @return BelongsTo<TallyLink, $this> */
    public function link(): BelongsTo
    {
        return $this->belongsTo(TallyLink::class, 'link_id');
    }

    /** Finished tasks are only history: keep a week. @return Builder<TallyTask> */
    public function prunable(): Builder
    {
        return static::query()->whereIn('status', [self::DONE, self::FAILED])->where('done_at', '<', now()->subWeek());
    }
}
