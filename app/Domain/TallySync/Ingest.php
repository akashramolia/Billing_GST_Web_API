<?php

declare(strict_types=1);

namespace App\Domain\TallySync;

use App\Models\TallyConnection;
use App\Models\TallyLink;
use App\Models\TallyTask;
use App\Models\Voucher;

/** Stores what the connector read from Tally as links. Nothing is written to the books here; SyncRunner does that. */
final class Ingest
{
    private const CHUNK = 200;

    /** @return int how many new or changed records were stored */
    public function store(TallyConnection $connection, TallyTask $task, string $path): int
    {
        $kind = (string) $task->request['kind'];
        if ($task->purpose === 'index') {
            return $this->index($connection, $path);
        }
        $changed = 0;
        $seen = [];
        $max = 0;
        $chunk = [];
        $flush = function () use (&$chunk, &$changed, $connection, $kind): void {
            $changed += $kind === TallyLink::VOUCHER ? $this->vouchers($connection, $chunk) : $this->masters($connection, $kind, $chunk);
            $chunk = [];
        };
        foreach (TallyXml::each($path, [$kind === TallyLink::VOUCHER ? 'VOUCHER' : MasterReader::TAGS[$kind]]) as $el) {
            $d = $kind === TallyLink::VOUCHER ? VoucherReader::read($el) : MasterReader::read($kind, $el);
            if ($d['guid'] === '') {
                continue;
            }
            $seen[$d['id']] = true;
            $max = max($max, $d['alter_id']);
            $chunk[$d['guid']] = $d;
            if (count($chunk) >= self::CHUNK) {
                $flush();
            }
        }
        $flush();

        if (in_array($task->purpose, ['first', 'changes'], true)) {
            $connection->moveCursor($kind, $max);
        }
        // Read back after sending: Tally said it saved these, so they must be there.
        if ($task->purpose === 'verify') {
            $missing = TallyLink::query()->where('connection_id', $connection->id)->where('kind', TallyLink::VOUCHER)->where('state', TallyLink::SENT)
                ->whereIn('tally_id', array_diff($task->request['ids'] ?? [], array_keys($seen)))->get();
            foreach ($missing as $link) {
                $link->attention('refused', 'Tally answered that it saved this, but it is not there. Send it again.');
            }
        }

        return $changed;
    }

    /** @param array<string, array<string, mixed>> $rows by guid */
    private function masters(TallyConnection $connection, string $kind, array $rows): int
    {
        if ($rows === []) {
            return 0;
        }
        $links = TallyLink::query()->where('connection_id', $connection->id)->where('kind', $kind)->whereIn('tally_guid', array_map('strval', array_keys($rows)))->get()->keyBy('tally_guid');
        // Groups, units and voucher types are only looked up when something needs them.
        $lookup = in_array($kind, [TallyLink::GROUP, TallyLink::UNIT, TallyLink::VOUCHER_TYPE], true);
        $changed = 0;
        foreach ($rows as $guid => $d) {
            $link = $links->get($guid) ?? new TallyLink(['connection_id' => $connection->id, 'kind' => $kind, 'tally_guid' => $guid, 'origin' => TallyLink::FROM_TALLY]);
            $hash = sha1((string) json_encode(array_diff_key($d, ['alter_id' => 1])));
            $same = $link->exists && $link->tally_hash === $hash;
            $link->fill(['tally_id' => $d['id'], 'tally_alter_id' => $d['alter_id']]);
            if (! $same) {
                $link->fill(['name' => mb_substr($d['name'], 0, 255), 'data' => $d, 'tally_hash' => $hash, 'state' => $lookup ? TallyLink::SYNCED : TallyLink::INCOMING, 'reason' => null, 'message' => null]);
                if ($lookup) {
                    $link->type = $d['parent'];
                }
                $changed++;
            }
            $link->save();
        }

        return $changed;
    }

    /** @param array<string, array<string, mixed>> $rows by guid */
    private function vouchers(TallyConnection $connection, array $rows): int
    {
        $from = $connection->sync_from?->toDateString();
        $rows = array_filter($rows, fn (array $v) => $v['date'] !== null && $v['date'] >= $from);
        if ($rows === []) {
            return 0;
        }
        $base = fn () => TallyLink::query()->where('connection_id', $connection->id)->where('kind', TallyLink::VOUCHER);
        $byGuid = $base()->whereIn('tally_guid', array_map('strval', array_keys($rows)))->get()->keyBy('tally_guid');
        $byId = $base()->whereNull('tally_guid')->whereIn('tally_id', array_column($rows, 'id'))->get()->keyBy('tally_id');

        $changed = 0;
        foreach ($rows as $guid => $v) {
            $link = $byGuid->get($guid) ?? $byId->get($v['id']);
            if ($link === null) {
                $ours = VoucherXml::voucherId($v['remote_id'], $connection->company_id) ?? VoucherXml::voucherId((string) $guid, $connection->company_id);
                if ($ours !== null) {
                    $link = $base()->where('record_id', $ours)->first();
                    if ($link === null && Voucher::query()->whereKey($ours)->exists()) {
                        $link = new TallyLink(['connection_id' => $connection->id, 'kind' => TallyLink::VOUCHER, 'record_id' => $ours, 'origin' => TallyLink::FROM_ARISTO]);
                    }
                }
            }
            $link ??= new TallyLink(['connection_id' => $connection->id, 'kind' => TallyLink::VOUCHER, 'origin' => TallyLink::FROM_TALLY]);
            $link->fill(['tally_guid' => $guid, 'tally_id' => $v['id'], 'tally_alter_id' => $v['alter_id']]);

            $hash = VoucherReader::hash($v);
            // An entry of ours that waits to be sent again is not compared with the old copy in Tally.
            $waiting = $link->origin === TallyLink::FROM_ARISTO && $link->state === TallyLink::OUTGOING;
            $left = $link->state === TallyLink::SKIPPED && $link->reason === 'user';
            if (! $waiting && ! $left && ($link->tally_hash !== $hash || $link->state === TallyLink::SENT)) {
                $link->fill([
                    'name' => mb_substr($v['number'] !== '' ? $v['number'] : 'No number', 0, 255), 'type' => mb_substr($v['type'], 0, 100),
                    'date' => $v['date'], 'amount' => (string) VoucherApplier::total($v), 'data' => $v,
                    'state' => TallyLink::INCOMING, 'reason' => $link->reason === 'deleted_here' ? 'deleted_here' : null, 'message' => null,
                ]);
                // For Tally's own entries the hash is what we last read; for ours it is what we last agreed on.
                if ($link->isFromTally()) {
                    $link->tally_hash = $hash;
                }
                $changed++;
            }
            $link->save();
        }

        return $changed;
    }

    /** Compares the list of everything in Tally with what we know: asks again for changed entries, reports deleted ones. */
    private function index(TallyConnection $connection, string $path): int
    {
        $from = $connection->sync_from?->toDateString();
        $known = [];
        foreach (TallyLink::query()->where('connection_id', $connection->id)->where('kind', TallyLink::VOUCHER)->whereNotNull('tally_guid')
            ->toBase()->get(['id', 'tally_guid', 'tally_alter_id', 'state', 'reason']) as $row) {
            $known[$row->tally_guid] = $row;
        }
        $total = count($known);
        $again = [];
        foreach (TallyXml::each($path, ['VOUCHER']) as $el) {
            $guid = (string) TallyXml::text($el, 'GUID');
            $date = TallyXml::date(TallyXml::text($el, 'DATE'));
            if ($guid === '' || ($date !== null && $date < $from)) {
                continue;
            }
            if (! isset($known[$guid]) || (int) $known[$guid]->tally_alter_id !== TallyXml::int($el, 'ALTERID')) {
                $again[] = TallyXml::int($el, 'MASTERID');
            }
            unset($known[$guid]);
        }

        // Half the books gone is an old backup restored or the wrong company, not somebody deleting entries.
        if (count($known) > 20 && count($known) * 5 > $total) {
            $connection->status = TallyConnection::PAUSED;
            $connection->problem = count($known)." of {$total} entries are no longer in this Tally company. Was an old backup restored? Sync is paused; nothing was changed here.";

            return 0;
        }
        foreach ($known as $row) {
            $link = TallyLink::query()->findOrFail($row->id);
            if ($link->record_id === null) {
                $link->delete();
            } elseif ($link->reason !== 'deleted_there' && ! ($link->state === TallyLink::SKIPPED && $link->reason === 'user') && $link->state !== TallyLink::OUTGOING) {
                $link->attention('deleted_there', 'Deleted in Tally, but it is still in Aristo.');
            }
        }
        foreach (array_chunk($again, 50) as $ids) {
            Planner::export($connection, TallyLink::VOUCHER, 'again', ['ids' => $ids]);
        }

        return count($again);
    }
}
