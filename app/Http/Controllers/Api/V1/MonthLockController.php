<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Domain\Accounting\MonthLockService;
use App\Domain\Saas\SubscriberAdmin;
use App\Http\Controllers\Controller;
use App\Http\Resources\ApiResponse;
use App\Models\Account;
use App\Models\Company;
use App\Models\FinancialYear;
use App\Models\MonthLock;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

/** Month-wise bill locking (T-227): the business or an Aristo admin locks and unlocks. */
final class MonthLockController extends Controller
{
    public function __construct(private readonly MonthLockService $service) {}

    public function index(Request $request, Company $company): JsonResponse
    {
        $request->validate(['financial_year_id' => ['nullable', 'integer'], 'fy' => ['nullable', 'string', 'max:20']]);
        $today = now()->toDateString();
        $year = match (true) {
            $request->filled('financial_year_id') => FinancialYear::query()->findOrFail($request->integer('financial_year_id')),
            $request->filled('fy') => FinancialYear::query()->where('label', $request->string('fy')->toString())->firstOrFail(),
            default => FinancialYear::query()->where('start_date', '<=', $today)->where('end_date', '>=', $today)->first()
                ?? FinancialYear::query()->orderByDesc('start_date')->firstOrFail(),
        };

        return $this->months($company, $year);
    }

    public function store(Request $request, Company $company): JsonResponse
    {
        $month = $request->validate(['month' => ['required', 'date_format:Y-m']])['month'];
        $this->service->lock($company, $month, SubscriberAdmin::currentImpersonator() ?? $request->user());

        return $this->months($company, $this->yearOf($month));
    }

    public function destroy(Request $request, Company $company, string $month): JsonResponse
    {
        $this->service->unlock($company, $month, $request->user());

        return $this->months($company, $this->yearOf($month));
    }

    /** Admin API: every locked month of a subscriber, newest first. */
    public function adminIndex(Request $request, int $id): JsonResponse
    {
        $locks = $this->ofAccount($request, $id)->all();

        return ApiResponse::data(array_map(fn (MonthLock $l) => [
            'id' => $l->id, 'company_id' => $l->company_id, 'company_name' => $l->company?->name,
            'month' => $l->month, 'label' => $l->label(),
            'locked_by' => $l->locker?->name, 'locked_at' => $l->created_at?->toIso8601String(),
        ], $locks), ['totals' => ['count' => count($locks)]]);
    }

    public function adminDestroy(Request $request, int $id, int $lock): JsonResponse
    {
        $row = $this->ofAccount($request, $id)->firstWhere('id', $lock) ?? abort(404);
        $this->service->unlockAsAdmin($this->admin($request), $row);

        return response()->json(null, 204);
    }

    /** @return Collection<int, MonthLock> */
    private function ofAccount(Request $request, int $id): Collection
    {
        return MonthLockService::ofAccount(Account::query()->managedBy($this->admin($request))->findOrFail($id));
    }

    private function admin(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();

        return $user;
    }

    private function yearOf(string $month): FinancialYear
    {
        return FinancialYear::query()->where('start_date', '<=', $month.'-01')->where('end_date', '>=', $month.'-01')->firstOrFail();
    }

    private function months(Company $company, FinancialYear $year): JsonResponse
    {
        $rows = $this->service->months($company, $year);

        return ApiResponse::data($rows, [
            'fy' => $year->label,
            'can_unlock' => $this->service->canUnlock(),
            'unlock_hint' => MonthLockService::UNLOCK_HINT,
            'totals' => [
                'count' => count($rows),
                'locked' => count(array_filter($rows, fn ($r) => $r['is_locked'])),
                'sales' => array_sum(array_column($rows, 'sales_count')),
                'vouchers' => array_sum(array_column($rows, 'vouchers_count')),
            ],
        ]);
    }
}
