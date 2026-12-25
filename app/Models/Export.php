<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Prunable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Storage;

/** A file built for download (company backup ZIP). The link works for 24 hours, then the file is removed. */
class Export extends Model
{
    use BelongsToCompany;
    use Prunable;

    public const TYPE_COMPANY_BACKUP = 'company_backup';

    public const STATUS_PENDING = 'pending';

    public const STATUS_PROCESSING = 'processing';

    public const STATUS_DONE = 'done';

    public const STATUS_FAILED = 'failed';

    protected $fillable = ['user_id', 'type', 'financial_year_id', 'status', 'file_path', 'expires_at'];

    protected function casts(): array
    {
        return ['expires_at' => 'datetime'];
    }

    /** Set for a backup of one year. @return BelongsTo<FinancialYear, $this> */
    public function financialYear(): BelongsTo
    {
        return $this->belongsTo(FinancialYear::class);
    }

    public function isDownloadable(): bool
    {
        return $this->status === self::STATUS_DONE && $this->file_path !== null
            && $this->expires_at !== null && $this->expires_at->isFuture();
    }

    /** Expired downloads, and failed or stuck ones older than a day (daily model:prune). @return Builder<Export> */
    public function prunable(): Builder
    {
        return static::withoutGlobalScopes()->where(fn ($q) => $q->where('expires_at', '<', now())
            ->orWhere(fn ($q) => $q->whereNull('expires_at')->where('created_at', '<', now()->subDay())));
    }

    protected function pruning(): void
    {
        if ($this->file_path !== null) {
            Storage::disk('local')->delete($this->file_path);
        }
    }
}
