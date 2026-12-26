<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Actions\Masters\LedgerActions;
use App\Domain\Access\Access;
use App\Domain\Access\Permissions;
use App\Domain\Accounting\AuditTrail;
use App\Domain\Accounting\LedgerBalances;
use App\Domain\Accounting\PostingEngine;
use App\Domain\Reports\LedgerStatement;
use App\Enums\BillRefType;
use App\Enums\PartyType;
use App\Enums\VoucherType;
use App\Http\Controllers\Controller;
use App\Http\Resources\ApiResponse;
use App\Http\Resources\LedgerResource;
use App\Http\Resources\VoucherResource;
use App\Models\AccountGroup;
use App\Models\BillReference;
use App\Models\Company;
use App\Models\Ledger;
use App\Models\User;
use App\Models\Voucher;
use App\Support\Money;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Ledgers, and clients/suppliers (views over ledgers, module 06). The party type comes
 * from the route default `party` ('customer' | 'supplier' | null).
 */
final class LedgerController extends Controller
{
    public function __construct(private readonly LedgerActions $actions, private readonly LedgerBalances $balances) {}

    /** @return array<string, mixed> */
    public static function rules(bool $party): array
    {
        return [
            'name' => ['required', 'string', 'max:150'],
            'code' => ['nullable', 'string', 'max:40'],
            'group_id' => [$party ? 'nullable' : 'required', 'integer'],
            'opening_balance' => ['nullable', 'numeric', 'min:0', 'max:9999999999999'],
            'opening_type' => ['nullable', 'in:dr,cr'],
            'gst_applicable' => ['nullable', 'boolean'],
            'gstin' => ['nullable', 'string', 'size:15'],
            'pan' => ['nullable', 'string', 'size:10'],
            'address' => ['nullable', 'string', 'max:500'],
            'city' => ['nullable', 'string', 'max:100'],
            'state_id' => [$party ? 'required' : 'nullable', 'integer', 'exists:states,id'],
            'pincode' => ['nullable', 'digits:6'],
            'mobile' => ['nullable', 'regex:/^[6-9]\d{9}$/'],
            'email' => ['nullable', 'email'],
            'whatsapp_opt_in' => ['nullable', 'boolean'],
            'credit_limit' => ['nullable', 'numeric', 'min:0'],
            'credit_days' => ['nullable', 'integer', 'min:0', 'max:3650'],
            'bank_name' => ['nullable', 'string', 'max:100'],
            'bank_account_no' => ['nullable', 'string', 'max:40'],
            'ifsc' => ['nullable', 'string', 'size:11'],
            'maintain_bill_by_bill' => ['nullable', 'boolean'],
            'is_active' => ['nullable', 'boolean'],
        ];
    }

    private function partyType(Request $request): ?PartyType
    {
        $p = $request->route()?->defaults['party'] ?? null;

        return $p ? PartyType::from($p) : null;
    }

    public function index(Request $request, Company $company): JsonResponse
    {
        $party = $this->partyType($request);
        $q = Ledger::query()->with(['group', 'state'])
            ->when($party, fn ($q) => $q->where('party_type', $party->value))
            ->when($request->filled('group_id'), fn ($q) => $q->whereIn('group_id', AccountGroup::query()->findOrFail($request->integer('group_id'))->descendantIds()))
            ->when($request->filled('group_key'), fn ($q) => $q->whereIn('group_id', AccountGroup::query()->where('system_key', $request->string('group_key')->toString())->firstOrFail()->descendantIds()))
            ->when($request->filled('search'), function ($q) use ($request) {
                $s = '%'.$request->string('search')->toString().'%';
                $q->where(fn ($w) => $w->where('name', 'like', $s)->orWhere('mobile', 'like', $s)->orWhere('gstin', 'like', $s)->orWhere('city', 'like', $s));
            })
            ->when($request->has('active'), fn ($q) => $q->where('is_active', $request->boolean('active')))
            ->orderBy('name');

        $allIds = (clone $q)->reorder()->pluck('id')->map(fn ($id) => (int) $id)->all();
        $balances = $this->balances->closing(null, $allIds);
        $page = $q->paginate(ApiResponse::perPage());
        // A role that only needs the names (dropdowns) gets no balances.
        $page->getCollection()->each(function (Ledger $l) use ($balances): void {
            if (self::mayView($l->party_type)) {
                $l->balance = $balances[$l->id] ?? Money::zero();
            }
        });
        $areas = $party !== null ? [$party] : [null, ...PartyType::cases()];
        if (array_filter($areas, fn (?PartyType $p): bool => ! self::mayView($p)) !== []) {
            return ApiResponse::paginated($page, LedgerResource::class, ['count' => count($allIds)]);
        }

        // Closing balances of the whole filtered list (T-106).
        $dr = Money::zero();
        $cr = Money::zero();
        foreach ($balances as $b) {
            $b->isNegative() ? $cr = $cr->plus($b->abs()) : $dr = $dr->plus($b);
        }

        return ApiResponse::paginated($page, LedgerResource::class, ['count' => count($allIds), 'debit' => Money::str($dr), 'credit' => Money::str($cr)]);
    }

    public function show(Request $request, Company $company, Ledger $ledger): JsonResponse
    {
        $this->assertParty($request, $ledger);
        $ledger->load(['group', 'state']);
        if (self::mayView($ledger->party_type)) {
            $ledger->balance = $this->balances->balance($ledger);
        }

        return ApiResponse::data(new LedgerResource($ledger));
    }

    public function store(Request $request, Company $company): JsonResponse
    {
        $party = $this->partyType($request);
        $ledger = $this->actions->save($request->validate(self::rules($party !== null)), null, $party);

        return ApiResponse::data(new LedgerResource($ledger->load(['group', 'state'])), status: 201);
    }

    public function update(Request $request, Company $company, Ledger $ledger): JsonResponse
    {
        $this->assertParty($request, $ledger);
        $party = $this->partyType($request);
        $ledger = $this->actions->save($request->validate(self::rules($party !== null)), $ledger, $party);

        return ApiResponse::data(new LedgerResource($ledger->load(['group', 'state'])));
    }

    public function destroy(Request $request, Company $company, Ledger $ledger): JsonResponse
    {
        $this->assertParty($request, $ledger);
        $this->actions->delete($ledger);

        return response()->json(null, 204);
    }

    public function statement(Request $request, Company $company, Ledger $ledger, LedgerStatement $report): JsonResponse
    {
        $this->assertParty($request, $ledger);
        $data = $request->validate(['from' => ['nullable', 'date'], 'to' => ['nullable', 'date']]);

        return ApiResponse::data(...$report->forLedger($ledger, $data['from'] ?? null, $data['to'] ?? null));
    }

    public function balance(Request $request, Company $company, Ledger $ledger): JsonResponse
    {
        $v = $request->validate(['date' => ['nullable', 'date'], 'as_of' => ['nullable', 'date']]);
        $date = $v['as_of'] ?? $v['date'] ?? null;
        $b = $this->balances->balance($ledger, $date);

        return ApiResponse::data([
            'ledger_id' => $ledger->id, 'date' => $date, 'balance' => Money::str($b), 'amount' => Money::str($b->abs()),
            'dr_cr' => $b->isNegative() ? 'cr' : 'dr', 'balance_type' => $b->isNegative() ? 'Cr' : 'Dr',
        ]);
    }

    public function outstandingBills(Request $request, Company $company, Ledger $ledger, PostingEngine $posting): JsonResponse
    {
        $this->assertParty($request, $ledger);
        $bills = BillReference::query()->where('ledger_id', $ledger->id)->where('ref_type', BillRefType::New->value)
            ->orderBy('bill_date')->orderBy('id')->get()
            ->map(fn (BillReference $b) => [
                'id' => $b->id, 'voucher_id' => $b->voucher_id, 'bill_no' => $b->bill_no, 'bill_date' => $b->bill_date->toDateString(),
                'due_date' => $b->due_date?->toDateString(), 'amount' => $b->amount, 'pending' => Money::str($posting->outstanding($b)),
                'dr_cr' => $b->dr_cr->value, 'overdue_days' => $b->due_date && $b->due_date->isPast() ? (int) $b->due_date->diffInDays(now()) : 0,
            ])
            ->filter(fn ($b) => Money::of($b['pending'])->isPositive())->values();

        return ApiResponse::data($bills->all(), ['total_pending' => Money::str(Money::sum($bills->pluck('pending')))]);
    }

    /** Sales/purchase history of a client/supplier. */
    public function history(Request $request, Company $company, Ledger $ledger): JsonResponse
    {
        $this->assertParty($request, $ledger);
        /** @var User $user */
        $user = $request->user();
        $page = Voucher::query()->with('party')->whereNotIn('voucher_type', VoucherType::memoValues())
            ->whereIn('voucher_type', Permissions::visibleTypes($user))
            ->where(fn ($w) => $w->where('party_ledger_id', $ledger->id)->orWhereHas('items', fn ($q) => $q->where('ledger_id', $ledger->id)))
            ->orderByDesc('date')->orderByDesc('id')->paginate(ApiResponse::perPage());

        return ApiResponse::paginated($page, VoucherResource::class);
    }

    /** Change history (who changed what) of a ledger, client or supplier (T-140). */
    public function audit(Request $request, Company $company, Ledger $ledger): JsonResponse
    {
        $this->assertParty($request, $ledger);

        return ApiResponse::data(AuditTrail::present($ledger));
    }

    private static function mayView(?PartyType $party): bool
    {
        return Access::can(Permissions::partyArea($party).'.view');
    }

    private function assertParty(Request $request, Ledger $ledger): void
    {
        $party = $this->partyType($request);
        abort_if($party !== null && $ledger->party_type !== $party, 404);
    }
}
