<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Domain\Access\Permissions;
use App\Domain\Accounting\AuditTrail;
use App\Domain\Accounting\VoucherInput;
use App\Domain\Accounting\VoucherService;
use App\Domain\Exceptions\DomainException;
use App\Enums\VoucherType;
use App\Http\Controllers\Controller;
use App\Http\Resources\ApiResponse;
use App\Http\Resources\VoucherResource;
use App\Models\Company;
use App\Models\SharedLink;
use App\Models\User;
use App\Models\Voucher;
use App\Pdf\InvoiceDesigns;
use App\Pdf\VoucherPdf;
use App\Support\Money;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * Every voucher type. The type comes from the route default `type` (/sales-invoices, /delivery-challans, …).
 */
final class VoucherController extends Controller
{
    public function __construct(private readonly VoucherService $service) {}

    private function type(Request $request): ?VoucherType
    {
        $t = $request->route()?->defaults['type'] ?? $request->query('type');

        return $t ? (VoucherType::tryFrom((string) $t) ?? throw new DomainException('Unknown voucher type.', 'VALIDATION_FAILED')) : null;
    }

    /** @return array<string, mixed> */
    public static function rules(VoucherType $type): array
    {
        $rules = [
            'client_uuid' => ['nullable', 'uuid'],
            'series_id' => ['nullable', 'integer'],
            'voucher_number' => ['nullable', 'string', 'max:40'],
            'date' => ['required', 'date_format:Y-m-d'],
            'narration' => ['nullable', 'string', 'max:1000'],
            'items' => ['required', 'array', 'min:1', 'max:500'],
            'items.*.narration' => ['nullable', 'string', 'max:255'],
        ];

        if ($type->hasItems()) {
            $rules += [
                'party_ledger_id' => [$type === VoucherType::Sales || $type === VoucherType::Purchase || $type->hasLedgerLines() ? 'nullable' : 'required', 'integer'],
                'main_ledger_id' => ['nullable', 'integer'],
                'sales_ledger_id' => ['nullable', 'integer'],
                'purchase_ledger_id' => ['nullable', 'integer'],
                'place_of_supply_state_id' => ['nullable', 'integer', 'exists:states,id'],
                'reverse_charge' => ['nullable', 'boolean'],
                'payment_terms' => ['nullable', 'string', 'max:255'],
                'credit_days' => ['nullable', 'integer', 'min:0', 'max:3650'],
                'template' => ['nullable', InvoiceDesigns::rule()],
                'billing_name' => ['nullable', 'string', 'max:150'],
                'billing_address' => ['nullable', 'string', 'max:500'],
                'billing_mobile' => ['nullable', 'string', 'max:20'],
                'reference_no' => [$type === VoucherType::Purchase ? 'required' : 'nullable', 'string', 'max:50'],
                'reference_date' => ['nullable', 'date_format:Y-m-d'],
                'items.*.product_id' => ['nullable', 'integer'],
                'items.*.ledger_id' => ['nullable', 'integer'],
                'items.*.description' => ['nullable', 'string', 'max:255'],
                'items.*.qty' => ['nullable', 'numeric', 'min:0', 'max:999999999'],
                'items.*.rate' => ['nullable', 'numeric', 'min:0', 'max:99999999999'],
                'items.*.amount' => ['nullable', 'numeric', 'min:0'],
                'items.*.discount_pct' => ['nullable', 'numeric', 'min:0', 'max:100'],
                'items.*.gst_rate' => ['nullable', 'numeric'],
                'items.*.hsn_sac' => ['nullable', 'regex:/^\d{4}(\d{2}(\d{2})?)?$/'],
            ];
            if ($type->isSalesSide()) {
                $rules += ['salesman_id' => ['nullable', 'integer']];
            }
            if ($type->sources() !== []) {
                $rules += ['source_voucher_ids' => ['sometimes', 'array', 'max:100'], 'source_voucher_ids.*' => ['integer']];
            }
            if ($type->hasLedgerLines()) {
                $rules += ['cash_bank_ledger_id' => ['nullable', 'integer'], 'itc_eligible' => ['nullable', 'boolean']];
            }
            if ($type === VoucherType::CreditNote || $type === VoucherType::DebitNote) {
                $rules += [
                    'original_voucher_id' => ['nullable', 'integer'],
                    'note_type' => ['nullable', 'in:item,financial'],
                    'reason' => ['required', 'string', 'max:255'],
                ];
            }
        } elseif ($type === VoucherType::StockJournal) {
            $rules += [
                'reason' => ['required', 'string', 'max:255'],
                'items.*.product_id' => ['required', 'integer'],
                'items.*.direction' => ['required', 'in:in,out'],
                'items.*.qty' => ['required', 'numeric', 'gt:0', 'max:999999999'],
                'items.*.rate' => ['nullable', 'numeric', 'min:0', 'max:99999999999'],
            ];
        } elseif ($type === VoucherType::Journal) {
            $rules += [
                'items' => ['required', 'array', 'min:2', 'max:500'],
                'items.*.ledger_id' => ['required', 'integer'],
                'items.*.dr_cr' => ['required', 'in:dr,cr'],
                'items.*.amount' => ['required', 'numeric', 'gt:0'],
                'items.*.allocations' => ['nullable', 'array'],
            ];
        } else {
            $rules += [
                'cash_bank_ledger_id' => ['required', 'integer'],
                'payment_mode' => ['required', 'in:cash,bank,upi,cheque'],
                'reference_no' => ['nullable', 'string', 'max:50'],
                'cheque_no' => ['nullable', 'string', 'max:20'],
                'cheque_date' => ['nullable', 'date_format:Y-m-d'],
                'items.*.ledger_id' => ['required', 'integer'],
                'items.*.amount' => ['required', 'numeric', 'gt:0'],
                'items.*.allocations' => ['nullable', 'array'],
                'items.*.allocations.*.type' => ['required', 'in:against,advance,on_account'],
                'items.*.allocations.*.bill_reference_id' => ['nullable', 'integer'],
                'items.*.allocations.*.amount' => ['required', 'numeric', 'gt:0'],
            ];
        }

        return $rules;
    }

    /**
     * A sales bill can't be saved without a customer (Akash 22 Dec). Only on save: `calculate` still
     * works while the form is being filled, and old bills saved without one still open and print.
     */
    private function requireCustomer(Request $request, VoucherType $type): void
    {
        if ($type === VoucherType::Sales) {
            $request->validate(
                ['party_ledger_id' => ['required', 'integer']],
                ['party_ledger_id.required' => VoucherInput::CUSTOMER_REQUIRED],
            );
        }
    }

    private function input(Request $request, VoucherType $type): VoucherInput
    {
        // `lines` is accepted as an alias of `items` (receipt/payment/journal bodies in the contract).
        if (! $request->has('items') && $request->has('lines')) {
            $request->merge(['items' => $request->input('lines')]);
        }
        $data = $request->validate(self::rules($type));
        // Never trust numbers as floats: re-read raw strings from the request.
        $data['items'] = array_map(function ($row) {
            return array_map(fn ($v) => is_float($v) || is_int($v) ? (string) $v : $v, (array) $row);
        }, $request->input('items', []));

        return VoucherInput::fromArray($type, $data);
    }

    public function index(Request $request, Company $company): JsonResponse
    {
        $type = $this->type($request);
        $q = Voucher::query()->with(['party', 'billedIn'])
            ->when($type, fn ($q) => $q->where('voucher_type', $type->value))
            ->whereIn('voucher_type', Permissions::visibleTypes($this->user($request)))
            ->when($request->filled('from'), fn ($q) => $q->where('date', '>=', $request->string('from')->toString()))
            ->when($request->filled('to'), fn ($q) => $q->where('date', '<=', $request->string('to')->toString()))
            ->when($request->filled('fy'), fn ($q) => $q->whereHas('financialYear', fn ($f) => $f->where('label', $request->string('fy')->toString())))
            ->when($request->filled('financial_year_id'), fn ($q) => $q->where('financial_year_id', $request->integer('financial_year_id')))
            ->when($request->filled('party_id'), fn ($q) => $q->where('party_ledger_id', $request->integer('party_id')))
            ->when($request->filled('note_type'), fn ($q) => $q->where('note_type', $request->string('note_type')->toString()))
            // Challans and proformas still to be billed.
            ->when($request->boolean('open'), fn ($q) => $q->posted()->whereNull('billed_in_id'))
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->string('status')->toString()))
            ->when($request->filled('search'), function ($q) use ($request) {
                $s = '%'.$request->string('search')->toString().'%';
                $q->where(fn ($w) => $w->where('voucher_number', 'like', $s)->orWhere('reference_no', 'like', $s)->orWhere('billing_name', 'like', $s));
            });

        $sort = $request->string('sort', '-date')->toString();
        $dir = str_starts_with($sort, '-') ? 'desc' : 'asc';
        $col = in_array(ltrim($sort, '-'), ['date', 'voucher_number', 'grand_total'], true) ? ltrim($sort, '-') : 'date';
        $q->orderBy($col, $dir)->orderBy('id', $dir);

        // Totals of posted vouchers over the whole filtered result (T-106).
        $t = (clone $q)->reorder()->where('status', 'posted')
            ->selectRaw('count(*) as cnt, coalesce(sum(grand_total), 0) as amount, coalesce(sum(taxable_total), 0) as taxable, coalesce(sum(cgst_total + sgst_total + igst_total), 0) as tax')
            ->toBase()->first();

        return ApiResponse::paginated($q->paginate(ApiResponse::perPage()), VoucherResource::class, [
            'count' => (int) ($t->cnt ?? 0),
            'amount' => Money::str((string) ($t->amount ?? '0')),
            'taxable' => Money::str((string) ($t->taxable ?? '0')),
            'tax' => Money::str((string) ($t->tax ?? '0')),
        ]);
    }

    public function show(Request $request, Company $company, Voucher $voucher): JsonResponse
    {
        $this->assertType($request, $voucher);

        return ApiResponse::data(new VoucherResource($voucher->load(VoucherResource::DETAIL_RELATIONS)));
    }

    public function calculate(Request $request, Company $company): JsonResponse
    {
        $type = $this->type($request) ?? abort(404);

        return ApiResponse::data($this->service->calculate($company, $this->input($request, $type)));
    }

    public function store(Request $request, Company $company): JsonResponse
    {
        $type = $this->type($request) ?? abort(404);
        $this->requireCustomer($request, $type);
        $voucher = $this->service->create($company, $this->input($request, $type), $request->user());

        return ApiResponse::data(new VoucherResource($voucher->load(VoucherResource::DETAIL_RELATIONS)), status: $voucher->wasRecentlyCreated ? 201 : 200);
    }

    public function update(Request $request, Company $company, Voucher $voucher): JsonResponse
    {
        $this->assertType($request, $voucher);
        $this->requireCustomer($request, $voucher->voucher_type);
        $voucher = $this->service->update($company, $voucher, $this->input($request, $voucher->voucher_type), $request->user());

        return ApiResponse::data(new VoucherResource($voucher->load(VoucherResource::DETAIL_RELATIONS)));
    }

    public function cancel(Request $request, Company $company, Voucher $voucher): JsonResponse
    {
        $this->assertType($request, $voucher);
        $reason = $request->validate(['reason' => ['required', 'string', 'max:255']])['reason'];

        return ApiResponse::data(new VoucherResource($this->service->cancel($voucher, $reason, $request->user())->load(VoucherResource::DETAIL_RELATIONS)));
    }

    /** Tally-style delete (T-069): 204, or 422 with a code when refused (locked FY, linked notes, adjusted bills). */
    public function destroy(Request $request, Company $company, Voucher $voucher): JsonResponse
    {
        $this->assertType($request, $voucher);
        $this->service->delete($voucher, $request->user());

        return response()->json(null, 204);
    }

    public function duplicate(Request $request, Company $company, Voucher $voucher): JsonResponse
    {
        $this->assertType($request, $voucher);

        return ApiResponse::data($this->service->duplicatePayload($voucher));
    }

    /** An unsaved sales or purchase bill made from the chosen challans / proformas of one party (module 26). */
    public function billPayload(Request $request, Company $company): JsonResponse
    {
        $ids = $request->validate(['voucher_ids' => ['required', 'array', 'min:1', 'max:100'], 'voucher_ids.*' => ['integer']])['voucher_ids'];
        $vouchers = Voucher::query()->whereIn('id', $ids)->orderBy('date')->orderBy('id')->get()->all();
        abort_if($vouchers === [] || count($vouchers) !== count(array_unique($ids)), 404);
        $seen = Permissions::visibleTypes($this->user($request));
        abort_if(array_filter($vouchers, fn (Voucher $v): bool => ! in_array($v->voucher_type->value, $seen, true)) !== [], 404);

        return ApiResponse::data($this->service->billPayload($vouchers));
    }

    /** Who created, edited, cancelled or deleted it, with each changed field (T-140). */
    public function history(Request $request, Company $company, Voucher $voucher): JsonResponse
    {
        return ApiResponse::data(AuditTrail::present($voucher));
    }

    public function pdf(Request $request, Company $company, Voucher $voucher, VoucherPdf $pdf): Response
    {
        $this->assertType($request, $voucher);
        $data = $request->validate(['format' => ['nullable', InvoiceDesigns::rule()], 'copy' => ['nullable', 'in:original,duplicate,triplicate']]);

        return $pdf->download($company, $voucher, $data['format'] ?? null, $data['copy'] ?? 'original');
    }

    public function shareLink(Request $request, Company $company, Voucher $voucher): JsonResponse
    {
        $this->assertType($request, $voucher);
        $link = SharedLink::query()->create([
            'voucher_id' => $voucher->id,
            'token' => Str::random(48),
            'expires_at' => now()->addDays((int) config('billing.share_link_days')),
        ]);
        $url = route('share.show', ['token' => $link->token]);
        $message = strtr((string) $company->setting('whatsapp_message'), [
            '{party}' => (string) ($voucher->billing_name ?? $voucher->party->name ?? 'Customer'),
            '{type}' => $voucher->voucher_type->label(),
            '{number}' => $voucher->voucher_number,
            '{date}' => $voucher->date->format('d-m-Y'),
            '{total}' => Money::format($voucher->grand_total),
            '{link}' => $url,
        ]);
        $mobile = preg_replace('/\D/', '', (string) ($voucher->billing_mobile ?? $voucher->party->mobile ?? ''));
        if (strlen((string) $mobile) === 10) {
            $mobile = '91'.$mobile;
        }

        return ApiResponse::data([
            'id' => $link->id,
            'url' => $url,
            'expires_at' => $link->expires_at->toIso8601String(),
            'message' => $message,
            'whatsapp_url' => 'https://wa.me/'.($mobile ?: '').'?text='.rawurlencode($message),
        ], status: 201);
    }

    public function revokeShareLink(Company $company, SharedLink $sharedLink): JsonResponse
    {
        $sharedLink->update(['revoked_at' => now()]);

        return response()->json(null, 204);
    }

    private function user(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();

        return $user;
    }

    private function assertType(Request $request, Voucher $voucher): void
    {
        $type = $request->route()?->defaults['type'] ?? null;
        abort_if($type !== null && $voucher->voucher_type->value !== $type, 404);
    }
}
