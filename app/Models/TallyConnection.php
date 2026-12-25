<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A company's link with one Tally company through the Windows connector (module 24). */
class TallyConnection extends Model
{
    use BelongsToCompany;

    /** Not connected: no connector, or the user disconnected. */
    public const OFF = 'off';

    /** Connector paired; the user still has to pick the Tally company and the start date. */
    public const CHOOSE = 'choose';

    /** First read of Tally. Nothing is written on either side yet. */
    public const READING = 'reading';

    /** Everything is read; the user checks the counts and presses Start. */
    public const REVIEW = 'review';

    public const ACTIVE = 'active';

    public const PAUSED = 'paused';

    /** The Windows connector's connection. */
    public const PURPOSE_SYNC = 'sync';

    /** Lives only while an XML file is read (BooksXmlImporter). */
    public const PURPOSE_FILE = 'file';

    protected $guarded = ['id', 'company_id'];

    protected $attributes = ['status' => self::OFF, 'purpose' => self::PURPOSE_SYNC];

    protected $hidden = ['pair_code_hash', 'token_hash'];

    protected function casts(): array
    {
        return [
            'pair_code_expires_at' => 'datetime',
            'open_companies' => 'array',
            'sync_from' => 'date',
            'settings' => 'array',
            'cursors' => 'array',
            'last_seen_at' => 'datetime',
            'tally_seen_at' => 'datetime',
            'last_read_at' => 'datetime',
            'last_checked_at' => 'datetime',
        ];
    }

    /** @return HasMany<TallyLink, $this> */
    public function links(): HasMany
    {
        return $this->hasMany(TallyLink::class, 'connection_id');
    }

    /** @return HasMany<TallyTask, $this> */
    public function tasks(): HasMany
    {
        return $this->hasMany(TallyTask::class, 'connection_id');
    }

    /**
     * The user who connected Tally; entries brought in are recorded under their name.
     *
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function isConnected(): bool
    {
        return $this->status !== self::OFF;
    }

    /** Started, whether running or paused: bills that came from Tally are changed in Tally only. */
    public function isStarted(): bool
    {
        return in_array($this->status, [self::ACTIVE, self::PAUSED], true);
    }

    /** The connector called in during the last few minutes. */
    public function isOnline(): bool
    {
        return $this->last_seen_at !== null && $this->last_seen_at->gt(now()->subMinutes(5));
    }

    /** Tally answered during the last few minutes, with the linked company open. */
    public function tallyIsOpen(): bool
    {
        return $this->isOnline() && $this->tally_seen_at !== null && $this->tally_seen_at->gt(now()->subMinutes(5));
    }

    public function setting(string $key, mixed $default = null): mixed
    {
        return data_get($this->settings ?? [], $key, $default);
    }

    public function putSetting(string $key, mixed $value): void
    {
        $settings = $this->settings ?? [];
        data_set($settings, $key, $value);
        $this->settings = $settings;
    }

    public function cursor(string $key): int
    {
        return (int) ($this->cursors[$key] ?? 0);
    }

    public function moveCursor(string $key, int $value): void
    {
        if ($value > $this->cursor($key)) {
            $this->cursors = array_merge($this->cursors ?? [], [$key => $value]);
        }
    }
}
