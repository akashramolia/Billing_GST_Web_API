<?php

declare(strict_types=1);

namespace App\Domain\TallySync;

use App\Domain\Exceptions\DomainException;
use App\Enums\VoucherType;
use App\Models\TallyConnection;
use App\Models\TallyLink;
use App\Models\Voucher;

/**
 * What VoucherService tells the Tally sync. Two rules (module 24): an entry made in Tally is changed in Tally only, and an
 * entry made here is queued for Tally each time it is saved. Companies without a running sync are not affected.
 */
final class TallyOutbox
{
    private int $applying = 0;

    /**
     * Runs a change that comes from Tally itself: no guard, and nothing is sent back.
     *
     * @template T
     *
     * @param  callable(): T  $change
     * @return T
     */
    public function applying(callable $change): mixed
    {
        $this->applying++;
        try {
            return $change();
        } finally {
            $this->applying--;
        }
    }

    public function assertEditable(Voucher $voucher): void
    {
        if ($this->applying === 0 && $this->isFromTally($voucher)) {
            throw new DomainException('This entry was made in Tally. Change it in Tally and it will change here at the next sync.', 'MANAGED_IN_TALLY');
        }
    }

    /** Made in Tally, while the sync is on (or paused). */
    public function isFromTally(Voucher $voucher): bool
    {
        return TallyLink::query()->where('kind', TallyLink::VOUCHER)->where('record_id', $voucher->id)->where('origin', TallyLink::FROM_TALLY)
            ->whereHas('connection', fn ($q) => $q->whereIn('status', [TallyConnection::ACTIVE, TallyConnection::PAUSED]))
            ->exists();
    }

    public function saved(Voucher $voucher): void
    {
        $connection = $this->applying === 0 ? $this->connection($voucher) : null;
        if ($connection === null || $voucher->isCancelled()) {
            return;
        }
        $link = $this->link($connection, $voucher);
        if ($link === null) {
            if (self::isSent($connection, $voucher)) {
                self::queue($connection, $voucher);
            }

            return;
        }
        // "Leave it out" stays that way until the user says otherwise.
        if ($link->state !== TallyLink::SKIPPED) {
            self::queue($connection, $voucher, $link);
        }
    }

    public function cancelled(Voucher $voucher): void
    {
        $connection = $this->applying === 0 ? $this->connection($voucher) : null;
        $link = $connection !== null ? $this->link($connection, $voucher) : null;
        if ($connection === null || $link === null) {
            return;
        }
        if ($link->tally_id === null && $link->state !== TallyLink::SENT) {
            $link->delete();

            return;
        }
        self::queue($connection, $voucher, $link);
    }

    public function deleted(Voucher $voucher): void
    {
        $connection = $this->applying === 0 ? $this->connection($voucher) : null;
        $link = $connection !== null ? $this->link($connection, $voucher) : null;
        if ($connection === null || $link === null) {
            return;
        }
        if ($link->tally_id === null && $link->state !== TallyLink::SENT) {
            $link->delete();

            return;
        }
        $link->record_id = null;
        $link->attention('deleted_here', 'Deleted in Aristo, but it is still in Tally.');
    }

    /** Is this voucher one that goes to Tally? */
    public static function isSent(TallyConnection $connection, Voucher $voucher): bool
    {
        return $connection->sync_from !== null
            && $voucher->date->toDateString() >= $connection->sync_from->toDateString()
            && self::sends($connection, $voucher->voucher_type);
    }

    public static function sends(TallyConnection $connection, VoucherType $type): bool
    {
        return $type->tallyParent() !== null && (bool) $connection->setting('send.'.$type->value, true);
    }

    public static function queue(TallyConnection $connection, Voucher $voucher, ?TallyLink $link = null): TallyLink
    {
        $link ??= new TallyLink(['connection_id' => $connection->id, 'kind' => TallyLink::VOUCHER, 'record_id' => $voucher->id, 'origin' => TallyLink::FROM_ARISTO]);
        $link->fill([
            'name' => $voucher->voucher_number, 'type' => $voucher->voucher_type->label(), 'date' => $voucher->date, 'amount' => $voucher->grand_total,
            'state' => TallyLink::OUTGOING, 'reason' => null, 'message' => null, 'data' => null,
        ])->save();

        return $link;
    }

    private function connection(Voucher $voucher): ?TallyConnection
    {
        return TallyConnection::query()->where('company_id', $voucher->company_id)->whereIn('status', [TallyConnection::ACTIVE, TallyConnection::PAUSED])->first();
    }

    private function link(TallyConnection $connection, Voucher $voucher): ?TallyLink
    {
        return TallyLink::query()->where('connection_id', $connection->id)->where('kind', TallyLink::VOUCHER)->where('record_id', $voucher->id)->first();
    }
}
