<?php

declare(strict_types=1);

namespace App\Domain\TallySync;

use App\Domain\Export\TallyMasters;
use App\Enums\VoucherType;
use App\Models\TallyConnection;
use App\Models\TallyLink;
use App\Models\TallyTask;
use App\Models\Voucher;
use Carbon\CarbonImmutable;

/** Decides what the connector should ask Tally next, and what to send it. */
final class Planner
{
    /** Minutes between reads of what changed in Tally. */
    public const EVERY = 10;

    private const PUSH_AT_ONCE = 5;

    private const MAX_ATTEMPTS = 3;

    /** @param array<string, mixed> $limits from, to, after_alter_id or ids */
    public static function export(TallyConnection $connection, string $kind, string $purpose, array $limits = []): TallyTask
    {
        [$object, $fields] = $kind === TallyLink::VOUCHER
            ? ['Voucher', $purpose === 'index' ? VoucherReader::INDEX_FIELDS : VoucherReader::FIELDS]
            : MasterReader::KINDS[$kind];
        if ($kind === TallyLink::VOUCHER) {
            $limits += ['from' => $connection->sync_from?->toDateString(), 'to' => CarbonImmutable::now()->addYear()->toDateString()];
        } elseif ($connection->sync_from !== null) {
            // Opening balances are as on the first day of the sync.
            $limits += ['from' => $connection->sync_from->toDateString(), 'to' => CarbonImmutable::now()->toDateString()];
        }

        return $connection->tasks()->create(['op' => TallyTask::EXPORT, 'purpose' => $purpose, 'request' => ['kind' => $kind, 'object' => $object, 'fields' => $fields] + $limits]);
    }

    /** The first read: all masters, then the vouchers month by month, then a check that nothing was missed meanwhile. */
    public static function firstRead(TallyConnection $connection): void
    {
        foreach (array_keys(MasterReader::KINDS) as $kind) {
            self::export($connection, $kind, 'first');
        }
        $from = CarbonImmutable::parse($connection->sync_from);
        $last = CarbonImmutable::now()->startOfMonth();
        while ($from->lessThan($last)) {
            self::export($connection, TallyLink::VOUCHER, 'first', ['from' => $from->toDateString(), 'to' => $from->endOfMonth()->toDateString()]);
            $from = $from->addMonth()->startOfMonth();
        }
        self::export($connection, TallyLink::VOUCHER, 'first', ['from' => $from->toDateString()]);
        self::export($connection, TallyLink::VOUCHER, 'index');
    }

    /** Queues a read of what changed in Tally, when it is time. */
    public static function changes(TallyConnection $connection): void
    {
        $busy = $connection->tasks()->where('op', TallyTask::EXPORT)->whereIn('status', [TallyTask::WAITING, TallyTask::SENT])->exists();
        $asked = (bool) $connection->setting('sync_now', false);
        if ($busy || (! $asked && $connection->last_read_at !== null && $connection->last_read_at->gt(now()->subMinutes(self::EVERY)))) {
            return;
        }
        foreach (array_keys(MasterReader::KINDS) as $kind) {
            self::export($connection, $kind, 'changes', ['after_alter_id' => $connection->cursor($kind)]);
        }
        self::export($connection, TallyLink::VOUCHER, 'changes', ['after_alter_id' => $connection->cursor(TallyLink::VOUCHER)]);
        // Deleted entries never show up as changes, so the full list is compared once a day, and when asked.
        if ($asked || $connection->last_checked_at === null || $connection->last_checked_at->lt(now()->subDay())) {
            self::export($connection, TallyLink::VOUCHER, 'index');
            $connection->last_checked_at = now();
        }
        $connection->putSetting('sync_now', false);
        $connection->last_read_at = now();
        $connection->save();
    }

    /** Turns entries waiting for Tally into tasks. */
    public static function sends(TallyConnection $connection, TallyMasters $masters): void
    {
        $open = $connection->tasks()->where('op', TallyTask::IMPORT)->whereIn('status', [TallyTask::WAITING, TallyTask::SENT])->count();
        $links = $connection->links()->where('kind', TallyLink::VOUCHER)->where('state', TallyLink::OUTGOING)
            ->whereNotIn('id', $connection->tasks()->whereIn('status', [TallyTask::WAITING, TallyTask::SENT])->whereNotNull('link_id')->select('link_id'))
            ->orderBy('date')->orderBy('id')->limit(max(0, self::PUSH_AT_ONCE - $open))->get();
        if ($links->isEmpty()) {
            return;
        }
        $xml = new VoucherXml($connection, $connection->company()->firstOrFail(), new TallyNames($connection), $masters);
        foreach ($links as $link) {
            $voucher = $link->record_id !== null ? Voucher::query()->find($link->record_id) : null;
            if ($voucher === null || $voucher->isCancelled()) {
                if ($link->tally_id === null) {
                    $link->delete();

                    continue;
                }
                $type = $voucher !== null ? $voucher->voucher_type : self::typeByLabel((string) $link->type);
                $parts = VoucherXml::cancel(($voucher->date ?? $link->date)->toDateString(), $link->tally_id, $type !== null ? VoucherXml::typeName($connection, $type) : (string) $link->type);
            } else {
                $parts = $xml->parts($voucher);
            }
            $connection->tasks()->create(['link_id' => $link->id, 'op' => TallyTask::IMPORT, 'purpose' => 'send', 'request' => ['parts' => $parts]]);
            $link->update(['state' => TallyLink::SENT, 'tally_hash' => null]);
        }
    }

    /** Hands out the next work: one read, or a few entries to save. @return list<TallyTask> */
    public static function next(TallyConnection $connection): array
    {
        // No answer for ten minutes: the connector was closed in between. Ask again, but not forever.
        foreach ($connection->tasks()->where('status', TallyTask::SENT)->where('sent_at', '<', now()->subMinutes(10))->get() as $task) {
            if ($task->attempts < self::MAX_ATTEMPTS) {
                $task->update(['status' => TallyTask::WAITING]);

                continue;
            }
            $task->update(['status' => TallyTask::FAILED, 'error' => 'No answer from Tally.', 'done_at' => now()]);
            $task->link?->attention('no_answer', 'Tally did not answer. Check in Tally if this entry is there before sending it again.');
        }
        if ($connection->tasks()->where('status', TallyTask::SENT)->exists()) {
            return [];
        }
        $first = $connection->tasks()->where('status', TallyTask::WAITING)->orderBy('id')->first();
        if ($first === null) {
            return [];
        }
        $tasks = $first->op === TallyTask::EXPORT ? collect([$first])
            : $connection->tasks()->where('status', TallyTask::WAITING)->where('op', TallyTask::IMPORT)->orderBy('id')->limit(self::PUSH_AT_ONCE)->get();
        foreach ($tasks as $task) {
            $task->update(['status' => TallyTask::SENT, 'sent_at' => now(), 'attempts' => $task->attempts + 1]);
        }

        return $tasks->values()->all();
    }

    private static function typeByLabel(string $label): ?VoucherType
    {
        foreach (VoucherType::cases() as $type) {
            if (in_array($label, [$type->label(), 'Aristo '.$type->label()], true)) {
                return $type;
            }
        }

        return null;
    }
}
