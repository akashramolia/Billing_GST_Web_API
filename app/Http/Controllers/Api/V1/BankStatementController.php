<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Domain\BankStatements\BankStatementService;
use App\Http\Controllers\Controller;
use App\Http\Resources\ApiResponse;
use App\Models\BankStatement;
use App\Models\BankStatementLine;
use App\Models\Company;
use App\Models\Ledger;
use App\Support\Money;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Bank statement import for the app (module 25, T-231): admins and group admins only, others get 403. */
final class BankStatementController extends Controller
{
    public function __construct(private readonly BankStatementService $service) {}

    /** Bank accounts to choose from, and the latest statements. */
    public function index(Company $company): JsonResponse
    {
        $this->adminsOnly();
        $rows = BankStatement::query()->with('ledger')->withCount(['lines', 'lines as saved_count' => fn ($q) => $q->where('status', BankStatementLine::IMPORTED)])->latest('id')->limit(50)->get();

        return ApiResponse::data($rows->map(fn (BankStatement $s): array => $this->head($s) + [
            'lines_count' => (int) $s->getAttribute('lines_count'), 'saved_count' => (int) $s->getAttribute('saved_count'),
        ])->all(), [
            'accounts' => BankStatementService::accounts()->map(fn (Ledger $l): array => ['id' => $l->id, 'name' => $l->name])->values()->all(),
            'totals' => ['count' => $rows->count(), 'lines' => (int) $rows->sum('lines_count'), 'saved' => (int) $rows->sum('saved_count')],
        ]);
    }

    public function store(Request $request, Company $company): JsonResponse
    {
        $this->adminsOnly();
        $data = $request->validate([
            'ledger_id' => ['required', 'integer'],
            'file' => ['required', 'file', 'mimes:pdf', 'max:'.config('billing.import_max_kb')],
            'password' => ['nullable', 'string', 'max:100'],
        ]);
        $bank = Ledger::query()->findOrFail((int) $data['ledger_id']);
        $file = $request->file('file');
        $path = $file->storeAs('bank-statements/'.$company->id, bin2hex(random_bytes(12)).'.pdf', 'local');

        return $this->answer($this->service->start($company, $bank, (string) $path, $file->getClientOriginalName(), $data['password'] ?? null), 201);
    }

    public function show(Company $company, BankStatement $bankStatement): JsonResponse
    {
        $this->adminsOnly();

        return $this->answer($bankStatement);
    }

    public function password(Request $request, Company $company, BankStatement $bankStatement): JsonResponse
    {
        $this->adminsOnly();
        $data = $request->validate(['password' => ['required', 'string', 'max:100']]);

        return $this->answer($this->service->unlock($company, $bankStatement, $data['password']));
    }

    public function updateLine(Request $request, Company $company, BankStatement $bankStatement, int $line): JsonResponse
    {
        $this->adminsOnly();
        $data = $request->validate(['counter_ledger_id' => ['sometimes', 'nullable', 'integer'], 'selected' => ['sometimes', 'boolean']]);
        if (isset($data['counter_ledger_id'])) {
            $data['counter_ledger_id'] = (int) $data['counter_ledger_id'];
        }
        if (isset($data['selected'])) {
            $data['selected'] = $request->boolean('selected');
        }
        $this->service->change($bankStatement->lines()->findOrFail($line), $data);

        // A ledger can also go to other entries of the same kind, so the whole statement is sent back.
        return $this->answer($bankStatement);
    }

    /** One change for many entries: a ledger, or whether Save takes them. */
    public function updateLines(Request $request, Company $company, BankStatement $bankStatement): JsonResponse
    {
        $this->adminsOnly();
        $data = $request->validate([
            'line_ids' => ['required', 'array', 'min:1', 'max:5000'], 'line_ids.*' => ['integer'],
            'counter_ledger_id' => ['required_without:selected', 'integer'], 'selected' => ['sometimes', 'boolean'],
        ]);
        $ids = array_map(intval(...), array_values($data['line_ids']));
        $result = null;
        if (isset($data['selected'])) {
            $result = ['changed' => $this->service->choose($bankStatement, $ids, $request->boolean('selected')), 'skipped' => 0, 'failed' => 0];
        }
        if (isset($data['counter_ledger_id'])) {
            $result = $this->service->assign($company, $bankStatement, $ids, (int) $data['counter_ledger_id'], $request->user());
        }

        return $this->answer($bankStatement, 200, ['result' => $result]);
    }

    public function commit(Request $request, Company $company, BankStatement $bankStatement): JsonResponse
    {
        $this->adminsOnly();
        $result = $this->service->import($company, $bankStatement, $request->user());

        return $this->answer($bankStatement->refresh(), 200, ['result' => $result]);
    }

    public function destroy(Company $company, BankStatement $bankStatement): JsonResponse
    {
        $this->adminsOnly();
        $this->service->discard($bankStatement);

        return response()->json(null, 204);
    }

    private function adminsOnly(): void
    {
        abort_unless(BankStatementService::allowed(), 403, BankStatementService::NOT_ALLOWED);
    }

    /** @return array<string, mixed> */
    private function head(BankStatement $s): array
    {
        return [
            'id' => $s->id, 'ledger_id' => $s->ledger_id, 'ledger_name' => $s->ledger?->name, 'file_name' => $s->file_name,
            'status' => $s->status, 'needs_password' => $s->status === BankStatement::LOCKED,
            'from' => $s->from_date?->toDateString(), 'to' => $s->to_date?->toDateString(),
            'opening' => $s->opening, 'closing' => $s->closing, 'account_mismatch' => $s->account_mismatch,
            'created_at' => $s->created_at?->toIso8601String(),
        ];
    }

    /** @param array<string, mixed> $meta */
    private function answer(BankStatement $s, int $status = 200, array $meta = []): JsonResponse
    {
        $lines = $s->lines()->with(['counterLedger', 'voucher'])->get();

        return ApiResponse::data($this->head($s) + [
            'lines' => $lines->map(fn (BankStatementLine $l): array => [
                'id' => $l->id, 'date' => $l->date->toDateString(), 'narration' => $l->narration, 'reference' => $l->reference,
                'withdrawal' => $l->withdrawal, 'deposit' => $l->deposit, 'balance' => $l->balance, 'balance_ok' => $l->balance_ok,
                'counter_ledger_id' => $l->counter_ledger_id, 'counter_ledger_name' => $l->counterLedger?->name,
                'status' => $l->status, 'selected' => $l->selected, 'error' => $l->error,
                'voucher_id' => $l->voucher_id, 'voucher_type' => $l->voucher?->voucher_type->value, 'voucher_number' => $l->voucher?->voucher_number,
            ])->all(),
        ], $meta + ['totals' => [
            'count' => $lines->count(),
            'withdrawal' => Money::str(Money::sum($lines->pluck('withdrawal'))), 'deposit' => Money::str(Money::sum($lines->pluck('deposit'))),
            'ready' => $lines->filter(fn (BankStatementLine $l): bool => $l->selected && $l->status !== BankStatementLine::IMPORTED)->count(),
        ]], status: $status);
    }
}
