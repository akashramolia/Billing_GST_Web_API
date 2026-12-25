<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One thing known on either side: a Tally record, the Aristo record it belongs to, and where it stands.
 *
 * @property array<string, mixed>|null $data What Tally sent, kept until it is saved here.
 */
class TallyLink extends Model
{
    use BelongsToCompany;

    public const GROUP = 'group';

    public const UNIT = 'unit';

    public const LEDGER = 'ledger';

    public const ITEM = 'item';

    public const VOUCHER_TYPE = 'vchtype';

    public const VOUCHER = 'voucher';

    /** Made in Tally: edited in Tally, read-only here. */
    public const FROM_TALLY = 'tally';

    /** Made here: edited here, Tally gets a copy. */
    public const FROM_ARISTO = 'aristo';

    /** Read from Tally, still to be saved here. */
    public const INCOMING = 'incoming';

    /** Saved here, still to be sent to Tally. */
    public const OUTGOING = 'outgoing';

    /** Sent to Tally; Tally's copy is read back on the next pull. */
    public const SENT = 'sent';

    public const SYNCED = 'synced';

    /** Needs the user: see reason and message. */
    public const ATTENTION = 'attention';

    /** Left out on purpose (a kind of entry Aristo does not keep, or the user said so). */
    public const SKIPPED = 'skipped';

    protected $guarded = ['id', 'company_id'];

    protected function casts(): array
    {
        return [
            'date' => 'date',
            'amount' => 'decimal:2',
            'data' => 'array',
            'synced_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<TallyConnection, $this> */
    public function connection(): BelongsTo
    {
        return $this->belongsTo(TallyConnection::class, 'connection_id');
    }

    public function isFromTally(): bool
    {
        return $this->origin === self::FROM_TALLY;
    }

    public function attention(string $reason, string $message): void
    {
        $this->state = self::ATTENTION;
        $this->reason = $reason;
        $this->message = mb_substr($message, 0, 500);
        $this->save();
    }

    public function done(?int $recordId = null): void
    {
        $this->record_id = $recordId ?? $this->record_id;
        $this->state = self::SYNCED;
        $this->reason = null;
        $this->message = null;
        $this->data = null;
        $this->synced_at = now();
        $this->save();
    }
}
