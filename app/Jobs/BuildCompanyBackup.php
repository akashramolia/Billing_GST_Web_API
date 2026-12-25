<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Domain\Backup\CompanyBackup;
use App\Models\Company;
use App\Models\Export;
use App\Models\FinancialYear;
use App\Support\Tenancy\CurrentCompany;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/** Builds a company data ZIP in the background (queue drained by the scheduler every minute). */
final class BuildCompanyBackup implements ShouldQueue
{
    use Queueable;

    public int $tries = 2;

    public int $timeout = 300;

    public function __construct(public readonly int $exportId) {}

    public function handle(CompanyBackup $backup, CurrentCompany $current): void
    {
        $export = Export::withoutGlobalScopes()->find($this->exportId);
        $company = $export ? Company::query()->find($export->company_id) : null;
        if ($export === null || $company === null || $export->status === Export::STATUS_DONE) {
            return;
        }
        $export->update(['status' => Export::STATUS_PROCESSING]);

        $path = $current->runAs($company, fn () => $backup->build($company, $export->financial_year_id === null ? null : FinancialYear::query()->findOrFail($export->financial_year_id)));

        $export->update(['status' => Export::STATUS_DONE, 'file_path' => $path, 'expires_at' => now()->addDay()]);
    }

    public function failed(?Throwable $e): void
    {
        Export::withoutGlobalScopes()->whereKey($this->exportId)->update(['status' => Export::STATUS_FAILED]);
    }
}
