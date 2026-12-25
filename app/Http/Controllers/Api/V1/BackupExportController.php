<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Actions\Backup\BackupExportActions;
use App\Http\Controllers\Controller;
use App\Http\Resources\ApiResponse;
use App\Models\Company;
use App\Models\Export;
use App\Models\FinancialYear;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Company data ZIP (module 20): POST /companies/{c}/backup-export, then poll GET /exports/{id} for the link. */
final class BackupExportController extends Controller
{
    public function __construct(private readonly BackupExportActions $actions) {}

    public function store(Request $request, Company $company): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $data = $request->validate(['financial_year_id' => ['nullable', 'integer']]);
        $year = isset($data['financial_year_id']) ? FinancialYear::query()->findOrFail((int) $data['financial_year_id']) : null;
        $export = $this->actions->start($company, $user, $year);

        return ApiResponse::data($this->actions->toArray($export), status: 202, message: 'Your company data is being prepared.');
    }

    public function show(Request $request, int $export): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $record = Export::withoutGlobalScopes()->with('company')->find($export);
        // Only exports of a company in the signed-in user's own account.
        abort_if($record === null || $record->company === null || $record->company->account_id !== $user->account_id, 404);

        return ApiResponse::data($this->actions->toArray($record));
    }
}
