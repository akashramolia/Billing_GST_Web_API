<?php

declare(strict_types=1);

namespace App\Actions\Backup;

use App\Jobs\BuildCompanyBackup;
use App\Models\Company;
use App\Models\Export;
use App\Models\FinancialYear;
use App\Models\User;
use Illuminate\Support\Facades\URL;

/** Company data download (module 20), shared by the API (app's Backup & export) and the web panel. */
final class BackupExportActions
{
    /** Starts a backup ZIP (whole company, or one financial year), or returns the one already being built in the last 10 minutes. */
    public function start(Company $company, User $user, ?FinancialYear $year = null): Export
    {
        $running = Export::withoutGlobalScopes()->where('company_id', $company->id)
            ->where('type', Export::TYPE_COMPANY_BACKUP)->where('financial_year_id', $year?->id)
            ->whereIn('status', [Export::STATUS_PENDING, Export::STATUS_PROCESSING])
            ->where('created_at', '>=', now()->subMinutes(10))
            ->latest('id')->first();
        if ($running !== null) {
            return $running;
        }

        $export = new Export(['user_id' => $user->id, 'type' => Export::TYPE_COMPANY_BACKUP, 'financial_year_id' => $year?->id, 'status' => Export::STATUS_PENDING]);
        $export->company_id = $company->id;
        $export->save();
        BuildCompanyBackup::dispatch($export->id)->afterCommit();
        activity()->performedOn($company)->causedBy($user)->log('company data export requested');

        return $export;
    }

    /** Signed link that works without signing in, until the file expires (24 hours). */
    public function downloadUrl(Export $export): ?string
    {
        return $export->isDownloadable() && $export->expires_at !== null
            ? URL::temporarySignedRoute('export.download', $export->expires_at, ['export' => $export->id])
            : null;
    }

    /** @return array{export_id: int, id: int, financial_year_id: ?int, status: string, url: ?string, expires_at: ?string, created_at: ?string} */
    public function toArray(Export $export): array
    {
        return [
            'export_id' => $export->id,
            'id' => $export->id,
            'financial_year_id' => $export->financial_year_id,
            'status' => $export->isDownloadable() || $export->status !== Export::STATUS_DONE ? $export->status : 'expired',
            'url' => $this->downloadUrl($export),
            'expires_at' => $export->expires_at?->toIso8601String(),
            'created_at' => $export->created_at?->toIso8601String(),
        ];
    }
}
