<?php

declare(strict_types=1);

namespace App\Domain\TallySync;

use App\Domain\Accounting\CompanyProvisioner;
use App\Domain\Exceptions\DomainException;
use App\Domain\Saas\PlanGate;
use App\Enums\VoucherType;
use App\Models\Company;
use App\Models\FinancialYear;
use App\Models\TallyConnection;
use App\Models\TallyLink;
use App\Models\User;
use App\Models\Voucher;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Storage;

/** What the user does on the "Tally sync" page. */
final class Connections
{
    public const CODE_MINUTES = 15;

    public function __construct(private readonly PlanGate $gate, private readonly CompanyProvisioner $provisioner, private readonly SyncRunner $runner) {}

    public function allowed(Company $company): bool
    {
        $account = $company->account;

        return $account !== null && $this->gate->allows($account, 'tally_sync');
    }

    public function for(Company $company): TallyConnection
    {
        return TallyConnection::query()->where('company_id', $company->id)->first() ?? new TallyConnection;
    }

    /** A code the user types into the connector. Only its hash is kept. */
    public function newCode(Company $company, ?User $user): string
    {
        $this->assertAllowed($company);
        $connection = $this->for($company);
        $letters = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
        $code = '';
        for ($i = 0; $i < 8; $i++) {
            $code .= $letters[random_int(0, strlen($letters) - 1)];
        }
        $connection->fill(['pair_code_hash' => self::hash($code), 'pair_code_expires_at' => now()->addMinutes(self::CODE_MINUTES), 'user_id' => $user?->id])->save();

        return substr($code, 0, 4).'-'.substr($code, 4);
    }

    public static function hash(string $secret): string
    {
        return hash('sha256', $secret);
    }

    /** Links the Tally company and starts reading it. Nothing is written on either side until start(). */
    public function choose(TallyConnection $connection, string $guid, string $from): void
    {
        $company = $connection->company()->firstOrFail();
        $this->assertAllowed($company);
        if (! in_array($connection->status, [TallyConnection::CHOOSE, TallyConnection::READING, TallyConnection::REVIEW], true)) {
            throw new DomainException('Connect the Tally connector first.');
        }
        $open = collect($connection->open_companies ?? [])->firstWhere('guid', $guid);
        if ($open === null) {
            throw new DomainException('Open this company in Tally and try again.', 'VALIDATION_FAILED', ['guid' => ['Open this company in Tally and try again.']]);
        }
        $date = CarbonImmutable::parse($from)->startOfDay();
        $begin = CarbonImmutable::parse($company->books_begin_date);
        $error = match (true) {
            $date->lessThan($begin) => 'Your books here begin on '.$begin->format('d-m-Y').'. Choose that date or a later one.',
            $date->isFuture() => 'Choose a date up to today.',
            default => null,
        };
        if ($error !== null) {
            throw new DomainException($error, 'VALIDATION_FAILED', ['sync_from' => [$error]]);
        }

        $connection->tasks()->delete();
        if ($connection->tally_guid !== null && $connection->tally_guid !== $guid) {
            $connection->links()->delete();
        }
        // Connected before: read everything again, as entries may have changed on both sides meanwhile.
        $connection->links()->update(['tally_hash' => null]);
        $connection->fill([
            'status' => TallyConnection::READING, 'tally_guid' => $guid, 'tally_company' => $open['name'], 'sync_from' => $date,
            'cursors' => [], 'problem' => null, 'last_read_at' => null, 'last_checked_at' => null,
        ])->save();
        Planner::firstRead($connection);
    }

    /** @param array<string, string|null> $ledgers our system_key => Tally ledger name */
    public function start(TallyConnection $connection, bool $ownTypes = true, bool $sendExisting = true, array $ledgers = []): void
    {
        $company = $connection->company()->firstOrFail();
        $this->assertAllowed($company);
        if ($connection->status !== TallyConnection::REVIEW) {
            throw new DomainException('Tally has not been read yet.');
        }
        $from = CarbonImmutable::parse($connection->sync_from);
        for ($start = CompanyProvisioner::fyStart($from); $start->lessThanOrEqualTo(now()); $start = $start->addYear()) {
            if (FinancialYear::query()->where('start_date', $start->toDateString())->doesntExist()) {
                $this->provisioner->createFinancialYear($company, $start);
            }
        }

        if (! $ownTypes) {
            foreach (VoucherType::sentToTally() as $type) {
                $connection->putSetting('types.'.$type->value, $type->tallyParent());
            }
        } else {
            $connection->putSetting('types', []);
        }
        $names = new TallyNames($connection);
        $chosen = [];
        foreach ($ledgers as $key => $name) {
            if ($name !== null && $name !== '' && ($known = $names->find(TallyLink::LEDGER, $name)) !== null) {
                $chosen[$key] = $known->name;
            }
        }
        $connection->putSetting('ledgers', $chosen);
        // Tally's opening balances fit only when nothing is booked here before the first day of the sync.
        $connection->putSetting('openings', Voucher::query()->where('date', '<', $from->toDateString())->doesntExist());
        $connection->putSetting('send_existing', $sendExisting);
        $connection->status = TallyConnection::ACTIVE;
        $connection->last_read_at = now();
        $connection->last_checked_at = now();
        $connection->problem = null;
        $connection->save();
    }

    /** Our ledgers that bills are booked to, which usually have another name in Tally. */
    public const LEDGERS = ['sales', 'purchase', 'sales_return', 'purchase_return', 'output_cgst', 'output_sgst', 'output_igst', 'input_cgst', 'input_sgst', 'input_igst', 'round_off'];

    /** The Tally ledger each of these most likely is; null where the user should look. @return array<string, string|null> */
    public function suggestedLedgers(TallyConnection $connection): array
    {
        $names = new TallyNames($connection);
        $sales = $purchase = $tax = $round = [];
        foreach ($connection->links()->where('kind', TallyLink::LEDGER)->whereNotNull('data')->orderBy('id')->get() as $link) {
            $name = (string) $link->name;
            $groups = $names->groupKeys($link->data['parent'] ?? null);
            $head = $link->data['tax_head'] ?? null;
            if ($head !== null) {
                $input = (bool) preg_match('/input|itc|inward|purchase|receivable/i', $name);
                $output = (bool) preg_match('/output|outward|sales|payable/i', $name);
                if (! $output) {
                    $tax['input_'.$head][$input ? 0 : 1][] = $name;
                }
                if (! $input) {
                    $tax['output_'.$head][$output ? 0 : 1][] = $name;
                }
            } elseif (in_array('sales', $groups, true)) {
                $sales[] = $name;
            } elseif (in_array('purchase', $groups, true)) {
                $purchase[] = $name;
            } elseif (preg_match('/\bround(ed|ing)?\s*-?\s*off\b|\brounding\b/i', $name)) {
                $round[] = $name;
            }
        }
        $only = fn (array $list): ?string => count($list) === 1 ? $list[0] : null;
        $out = ['sales' => $only($sales), 'purchase' => $only($purchase), 'round_off' => $only($round)];
        $out += ['sales_return' => $out['sales'], 'purchase_return' => $out['purchase']];
        foreach (self::LEDGERS as $key) {
            // "Output CGST" before a plain "CGST"; several ("CGST 9%", "CGST 2.5%") are left to the user.
            $out[$key] ??= isset($tax[$key]) ? $only($tax[$key][0] ?? $tax[$key][1]) : null;
        }

        return $out;
    }

    public function syncNow(TallyConnection $connection): void
    {
        $connection->putSetting('sync_now', true);
        $connection->save();
    }

    /** Reads Tally from the start again (a read failed, or the user wants another start date). */
    public function readAgain(TallyConnection $connection): void
    {
        if (! in_array($connection->status, [TallyConnection::READING, TallyConnection::REVIEW], true)) {
            throw new DomainException('Sync is already running.');
        }
        $connection->tasks()->delete();
        $connection->fill(['status' => TallyConnection::CHOOSE, 'problem' => null])->save();
    }

    public function pause(TallyConnection $connection): void
    {
        if ($connection->status === TallyConnection::ACTIVE) {
            $connection->update(['status' => TallyConnection::PAUSED]);
        }
    }

    public function resume(TallyConnection $connection): void
    {
        if ($connection->status === TallyConnection::PAUSED) {
            $connection->putSetting('sync_now', true);
            $connection->fill(['status' => TallyConnection::ACTIVE, 'problem' => null])->save();
        }
    }

    /** Stops the sync. Entries stay on both sides and can be edited here again; connecting the same company again continues. */
    public function disconnect(TallyConnection $connection): void
    {
        if (! $connection->exists) {
            return;
        }
        $connection->tasks()->delete();
        Storage::disk('local')->deleteDirectory(Connector::folder($connection));
        $connection->fill([
            'status' => TallyConnection::OFF, 'token_hash' => null, 'pair_code_hash' => null, 'device_name' => null, 'open_companies' => null, 'problem' => null,
            'last_seen_at' => null, 'tally_seen_at' => null,
        ])->save();
    }

    /** What the user can do about an entry that needs attention: action => button text. @return array<string, string> */
    public static function actions(TallyLink $link): array
    {
        if ($link->state !== TallyLink::ATTENTION) {
            return $link->state === TallyLink::SKIPPED && $link->reason === 'user' ? ['retry' => 'Try again'] : [];
        }
        $fromTally = $link->isFromTally();

        return match ($link->reason) {
            'same_number' => ['tally' => 'Same bill, use Tally\'s', 'leave' => 'Leave both'],
            'changed' => ['tally' => 'Use Tally\'s version', 'send' => 'Send ours again'],
            'number' => ['send' => 'Send again', 'leave' => 'Leave it'],
            'deleted_there' => $fromTally ? ['delete' => 'Delete here too', 'leave' => 'Keep it here'] : ['send' => 'Send again', 'leave' => 'Leave it'],
            'deleted_here' => ['cancel' => 'Cancel it in Tally', 'leave' => 'Leave it in Tally'],
            'check' => ['right' => 'I checked it, it is right'],
            'duplicate' => ['leave' => 'I fixed it in Tally'],
            default => $fromTally ? ['retry' => 'Try again', 'leave' => 'Leave it out'] : ['send' => 'Send again', 'leave' => 'Leave it out'],
        };
    }

    public function act(TallyConnection $connection, TallyLink $link, string $action): void
    {
        if (! array_key_exists($action, self::actions($link))) {
            throw new DomainException('This is not possible for this entry any more.');
        }
        switch ($action) {
            case 'right':
                $link->fill(['state' => TallyLink::SYNCED, 'reason' => null, 'message' => null])->save();
                break;
            case 'leave':
                $link->fill(['state' => TallyLink::SKIPPED, 'reason' => 'user', 'message' => 'Left out by you.'])->save();
                break;
            case 'retry':
                $this->runner->one($connection, $link);
                break;
            case 'tally':
                $this->runner->one($connection, $link, takeTallys: true);
                break;
            case 'delete':
                $this->runner->deleteHere($connection, $link);
                break;
            case 'cancel':
            case 'send':
                $link->fill(['state' => TallyLink::OUTGOING, 'reason' => $action === 'cancel' ? 'deleted_here' : null, 'message' => null, 'data' => null]);
                if ($link->reason === null && $link->record_id !== null && $link->getOriginal('reason') === 'deleted_there') {
                    // Tally no longer has the old copy, so this one is new to it.
                    $link->fill(['tally_guid' => null, 'tally_id' => null, 'tally_alter_id' => null]);
                }
                $link->save();
                break;
        }
    }

    private function assertAllowed(Company $company): void
    {
        if (! $this->allowed($company)) {
            throw new DomainException('Tally sync is not turned on for your account.', 'FORBIDDEN');
        }
    }
}
