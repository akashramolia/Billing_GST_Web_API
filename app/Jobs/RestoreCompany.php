<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Actions\Backup\RestoreActions;
use App\Domain\Backup\CompanyRestore;
use App\Domain\Exceptions\DomainException;
use App\Models\Import;
use App\Models\User;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Storage;
use Throwable;

/** Restores a checked backup ZIP as a new company (module 20), in the background because it can be large. */
final class RestoreCompany implements ShouldQueue
{
    use Queueable;

    /** Never twice by itself: a second run would make a second company. */
    public int $tries = 1;

    public int $timeout = 900;

    public function __construct(public readonly int $importId) {}

    public function handle(CompanyRestore $restore): void
    {
        $claimed = Import::withoutGlobalScopes()->whereKey($this->importId)->where('status', RestoreActions::QUEUED)->update(['status' => RestoreActions::RUNNING]);
        $import = Import::withoutGlobalScopes()->find($this->importId);
        $user = User::query()->find($import?->user_id);
        if ($claimed === 0 || $import === null || $user === null) {
            return;
        }
        try {
            $company = $restore->restore(Storage::disk('local')->path($import->file_path), $user, (string) $import->summary['name']);
            $import->update(['status' => RestoreActions::DONE, 'summary' => ['company_id' => $company->id] + $import->summary]);
        } catch (DomainException $e) {
            $import->update(['status' => RestoreActions::FAILED, 'errors' => [$e->getMessage()]]);
        }
        Storage::disk('local')->delete($import->file_path);
    }

    public function failed(?Throwable $e): void
    {
        Import::withoutGlobalScopes()->whereKey($this->importId)->update(['status' => RestoreActions::FAILED, 'errors' => json_encode(['The restore stopped with an error. Nothing was changed. Try again, or contact support.'])]);
    }
}
