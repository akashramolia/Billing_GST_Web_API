<?php

declare(strict_types=1);

namespace App\Domain\TallySync;

use App\Domain\Exceptions\DomainException;
use App\Domain\Export\TallyMasters;
use App\Models\Company;
use App\Models\TallyConnection;
use App\Models\TallyLink;
use App\Models\TallyTask;
use App\Models\Voucher;
use App\Support\Tenancy\CurrentCompany;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/** The conversation with the Windows connector: pair, poll for work, take the answers. */
final class Connector
{
    /** Seconds one request may spend saving entries. */
    private const WORK_SECONDS = 8;

    public function __construct(
        private readonly CurrentCompany $current,
        private readonly Connections $connections,
        private readonly SyncRunner $runner,
        private readonly Ingest $ingest,
        private readonly TallyMasters $masters,
    ) {}

    /** Trades the code from the page for a token. @return array{0: string, 1: Company} */
    public function pair(string $code, string $device, string $version): array
    {
        $hash = Connections::hash(strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', $code)));

        return DB::transaction(function () use ($hash, $device, $version): array {
            $connection = TallyConnection::query()->withoutGlobalScopes()->where('pair_code_hash', $hash)->where('pair_code_expires_at', '>', now())->lockForUpdate()->first();
            $company = $connection !== null ? Company::query()->find($connection->company_id) : null;
            if ($connection === null || $company === null || ! $this->connections->allowed($company)) {
                throw new DomainException('This code is not right or has expired. Make a new code on the Tally sync page in Aristo.', 'PAIR_CODE_INVALID');
            }
            $token = Str::random(64);
            $connection->fill([
                'pair_code_hash' => null, 'pair_code_expires_at' => null, 'token_hash' => Connections::hash($token),
                'device_name' => mb_substr($device, 0, 100), 'connector_version' => mb_substr($version, 0, 20), 'last_seen_at' => now(),
                // Pairing another PC keeps a running sync as it is.
                'status' => $connection->status === TallyConnection::OFF ? TallyConnection::CHOOSE : $connection->status,
            ])->save();

            return [$token, $company];
        });
    }

    /**
     * @param  array{version?: ?string, tally?: bool, error?: ?string, companies?: list<array{name: string, guid: string}>}  $state
     * @return array{status: string, wait: int, company: ?string, problem: ?string, tasks: list<array<string, mixed>>}
     */
    public function poll(TallyConnection $connection, array $state): array
    {
        $open = array_values(array_map(fn (array $c) => ['name' => mb_substr($c['name'], 0, 255), 'guid' => mb_substr($c['guid'], 0, 100)], $state['companies'] ?? []));
        $connection->fill(['last_seen_at' => now(), 'open_companies' => $open]);
        if (! empty($state['version'])) {
            $connection->connector_version = mb_substr($state['version'], 0, 20);
        }
        $ours = collect($open)->where('guid', $connection->tally_guid)->first();
        if ($ours !== null) {
            $connection->tally_company = $ours['name'];
        }
        $twins = $ours !== null && collect($open)->where('name', $ours['name'])->count() > 1;
        $problem = match (true) {
            ! ($state['tally'] ?? false) => 'Tally is not running on '.($connection->device_name ?? 'the PC').', or its connection setting is off.',
            $connection->tally_guid !== null && $ours === null => "Open the company \"{$connection->tally_company}\" in Tally.",
            $twins => 'Two companies with the same name are open in Tally. Close the other one.',
            default => null,
        };
        if ($problem === null) {
            $connection->tally_seen_at = now();
        }
        $connection->save();

        $more = $connection->status === TallyConnection::ACTIVE && $this->runner->run($connection, self::WORK_SECONDS);
        $connection->refresh();
        $answer = fn (int $wait, array $tasks = []) => [
            'status' => $connection->status, 'wait' => $wait, 'company' => $connection->tally_company, 'problem' => $problem ?? $connection->problem,
            'tasks' => array_map(fn (TallyTask $t) => ['id' => $t->id, 'op' => $t->op] + $t->request, $tasks),
        ];
        if ($more) {
            return $answer(1);
        }
        if ($problem !== null || ! in_array($connection->status, [TallyConnection::READING, TallyConnection::ACTIVE], true)) {
            return $answer($connection->status === TallyConnection::CHOOSE ? 10 : 30);
        }

        $tasks = Cache::lock('tally-plan:'.$connection->id, 60)->get(function () use ($connection): array {
            if ($connection->status === TallyConnection::ACTIVE) {
                $this->queueOurs($connection);
                Planner::sends($connection, $this->masters);
                Planner::changes($connection);
            }

            return Planner::next($connection);
        }) ?: [];

        return $answer($tasks !== [] ? 1 : ($connection->status === TallyConnection::READING ? 5 : 45), $tasks);
    }

    /** Inside the company's own folder, so it goes when the company is deleted. */
    public static function folder(TallyConnection $connection): string
    {
        return 'companies/'.$connection->company_id.'/tally';
    }

    /** @param resource $gzip */
    public function exported(TallyConnection $connection, TallyTask $task, $gzip): void
    {
        $disk = Storage::disk('local');
        $relative = self::folder($connection).'/'.$task->id.'.xml.gz';
        $disk->makeDirectory(dirname($relative));
        TallyXml::store($gzip, $disk->path($relative));
        try {
            $changed = $this->ingest->store($connection, $task, $disk->path($relative));
        } catch (DomainException $e) {
            $this->failed($connection, $task, $e->getMessage());

            return;
        }
        $task->update(['status' => TallyTask::DONE, 'done_at' => now(), 'error' => null]);
        // The page needs only the links; a customer's books are not kept a second time.
        $disk->delete($relative);

        if ($changed > 0 && in_array($task->request['kind'], [TallyLink::LEDGER, TallyLink::ITEM], true)) {
            $connection->links()->where('state', TallyLink::ATTENTION)->where('reason', 'missing')->update(['state' => TallyLink::INCOMING]);
        }
        $unfinished = $connection->tasks()->where('op', TallyTask::EXPORT)->where('status', '!=', TallyTask::DONE)->exists();
        if ($connection->status === TallyConnection::READING && ! $unfinished) {
            $connection->status = TallyConnection::REVIEW;
            $connection->problem = null;
        }
        $connection->save();
    }

    public function failed(TallyConnection $connection, TallyTask $task, string $error): void
    {
        $again = $task->op === TallyTask::EXPORT && $task->attempts < 3;
        $task->update(['status' => $again ? TallyTask::WAITING : TallyTask::FAILED, 'error' => mb_substr($error, 0, 500), 'done_at' => $again ? null : now()]);
        if ($again) {
            return;
        }
        if ($task->op === TallyTask::IMPORT) {
            $task->link?->attention('no_answer', 'Could not send to Tally: '.$error);

            return;
        }
        $connection->update(['problem' => mb_substr('Tally could not be read: '.$error, 0, 500)]);
    }

    /** @param list<array<string, mixed>> $parts Tally's answer to each part, the voucher last */
    public function imported(TallyConnection $connection, TallyTask $task, array $parts): void
    {
        $link = $task->link;
        $errors = array_merge(...array_map(fn ($p) => array_map('strval', $p['line_errors'] ?? []), $parts ?: [[]]));
        $answer = end($parts) ?: [];
        $n = fn (string $k): int => (int) ($answer[$k] ?? 0);
        $done = $n('created') + $n('altered') + $n('cancelled') + $n('combined');
        $good = $n('errors') === 0 && $n('exceptions') === 0 && $done > 0;
        $task->update(['status' => $good ? TallyTask::DONE : TallyTask::FAILED, 'done_at' => now(), 'error' => $good ? null : mb_substr(implode(' ', $errors), 0, 500)]);
        if ($link === null) {
            return;
        }
        $id = $n('last_voucher_id');
        // Edited here while Tally was saving it: it goes again, but we now know which entry it is in Tally.
        $edited = $link->state === TallyLink::OUTGOING;
        if (! $good) {
            if (! $edited) {
                $link->attention('refused', 'Tally did not accept this'.($errors !== [] ? ': '.implode(' ', array_unique($errors)) : '.'));
            }

            return;
        }
        if ($link->tally_id !== null && $n('created') > 0 && $id > 0 && $id !== $link->tally_id) {
            $link->attention('duplicate', 'Tally made a second copy instead of changing the first. Delete one of the two in Tally.');

            return;
        }
        if ($id > 0) {
            $link->tally_id ??= $id;
        }
        if (! $edited) {
            $link->fill(['state' => TallyLink::SENT, 'message' => null, 'data' => null, 'synced_at' => now()]);
        }
        $link->save();
        if ($link->tally_id !== null && ! $edited) {
            Planner::export($connection, TallyLink::VOUCHER, 'verify', ['ids' => [$link->tally_id]]);
        }
    }

    /** Once Tally's entries are in, the bills already made here go to Tally, except those it has. */
    private function queueOurs(TallyConnection $connection): void
    {
        if (! $connection->setting('send_existing', false)) {
            return;
        }
        self::unsent($connection)->orderBy('id')->each(function (Voucher $v) use ($connection): void {
            if (TallyOutbox::sends($connection, $v->voucher_type)) {
                TallyOutbox::queue($connection, $v);
            }
        });
        $connection->putSetting('send_existing', false);
        $connection->save();
    }

    /** @return Builder<Voucher> */
    public static function unsent(TallyConnection $connection)
    {
        return Voucher::query()->posted()->where('date', '>=', $connection->sync_from?->toDateString())
            ->whereNotIn('id', TallyLink::query()->where('kind', TallyLink::VOUCHER)->whereNotNull('record_id')->select('record_id'))
            // The same number with another bill in Tally: the user decides first.
            ->whereNotIn('voucher_number', TallyLink::query()->where('kind', TallyLink::VOUCHER)->where('reason', 'same_number')->whereNotNull('name')->select('name'));
    }
}
