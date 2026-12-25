<?php

declare(strict_types=1);

namespace App\Actions\Backup;

use App\Domain\Backup\CompanyRestore;
use App\Domain\Exceptions\DomainException;
use App\Domain\Saas\PlanGate;
use App\Jobs\RestoreCompany;
use App\Models\Company;
use App\Models\Import;
use App\Models\User;
use Illuminate\Support\Facades\Storage;

/**
 * Restore of a backup ZIP in two steps, shared by the API and the web page (module 20): check() reads the file and shows
 * what is in it, start() makes the new company in the background.
 */
final class RestoreActions
{
    public const TYPE = 'company_restore';

    public const CHECKED = 'checked';

    public const QUEUED = 'queued';

    public const RUNNING = 'running';

    public const DONE = 'done';

    public const FAILED = 'failed';

    public function __construct(private readonly CompanyRestore $restore, private readonly PlanGate $gate) {}

    /** @param string $path file on the local disk; it is removed when it is no backup */
    public function check(User $user, string $path): Import
    {
        try {
            $m = $this->restore->read(Storage::disk('local')->path($path));
        } catch (DomainException $e) {
            Storage::disk('local')->delete($path);

            throw $e;
        }

        return Import::query()->create(['user_id' => $user->id, 'type' => self::TYPE, 'file_path' => $path, 'status' => self::CHECKED, 'summary' => [
            'kind' => $m['kind'], 'year' => $m['year'], 'made_at' => $m['created_at'], 'company' => $m['company']['name'], 'gstin' => $m['company']['gstin'] ?? null,
            'name' => mb_substr((string) $m['company']['name'], 0, 180).($m['kind'] === 'year' ? " (FY {$m['year']})" : ' (restored)'),
            'vouchers' => $m['rows']['vouchers'], 'ledgers' => $m['rows']['ledgers'], 'products' => $m['rows']['products'],
        ]]);
    }

    public function start(Import $import, User $user, string $name): Import
    {
        $account = $user->account;
        if ($account === null || ! $this->gate->allows($account, 'create_company')) {
            throw new DomainException('Your plan does not allow more companies.', 'PLAN_LIMIT');
        }
        $name = trim($name);
        if ($name === '') {
            throw new DomainException('Give the restored company a name.', 'RESTORE_NAME');
        }
        if (Company::query()->where('account_id', $user->account_id)->where('name', $name)->exists()) {
            throw new DomainException("You already have a company named {$name}. Choose another name.", 'RESTORE_NAME');
        }
        $claimed = Import::query()->whereKey($import->id)->where('type', self::TYPE)->where('status', self::CHECKED)->update(['status' => self::QUEUED]);
        if ($claimed === 0) {
            throw new DomainException('This backup is already being restored. Upload the file again to restore it once more.', 'RESTORE_STARTED');
        }
        $import->refresh()->update(['user_id' => $user->id, 'summary' => ['name' => mb_substr($name, 0, 200)] + ($import->summary ?? [])]);
        RestoreCompany::dispatch($import->id)->afterCommit();

        return $import;
    }

    /** @return array<string, mixed> */
    public function toArray(Import $import): array
    {
        return ['id' => $import->id, 'status' => $import->status, 'error' => $import->errors[0] ?? null, 'created_at' => $import->created_at?->toIso8601String()]
            + array_intersect_key($import->summary ?? [], array_flip(['kind', 'year', 'made_at', 'company', 'gstin', 'name', 'vouchers', 'ledgers', 'products', 'company_id']));
    }
}
