<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Actions\Gst\EwayBillActions;
use App\Domain\Gst\Portal\EwayBillFile;
use App\Domain\Gst\Portal\PortalDocument;
use App\Http\Controllers\Controller;
use App\Http\Resources\ApiResponse;
use App\Models\Company;
use App\Models\EwayBill;
use App\Models\Voucher;
use App\Pdf\EwayBillPdf;
use App\Support\Money;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** E-way bills (module 28). The register is the report `eway-bill-register`. */
final class EwayBillController extends Controller
{
    public function __construct(private readonly EwayBillActions $actions) {}

    public function index(Request $request, Company $company): JsonResponse
    {
        $request->validate(['status' => ['nullable', 'in:'.implode(',', array_keys(EwayBill::STATUS))]]);
        $q = EwayBill::query()->when($request->filled('status'), fn ($q) => $q->where('status', $request->string('status')->toString()));
        $totals = ['count' => (clone $q)->count(), 'amount' => Money::str((string) (Voucher::query()->whereIn('id', (clone $q)->select('voucher_id'))->sum('grand_total') ?: '0'))];
        $page = $q->with('voucher.party')->orderByDesc('id')->paginate(ApiResponse::perPage());

        return ApiResponse::data($page->getCollection()->map(self::row(...))->all(), self::meta($page) + ['totals' => $totals]);
    }

    /** Bills with goods that have no e-way bill number yet; ?all=1 also shows those below the value limit. */
    public function pending(Request $request, Company $company): JsonResponse
    {
        $q = Voucher::query()->whereIn('id', EwayBillActions::candidates()->select('id'))->when(! $request->boolean('all'), fn ($q) => $q->where('grand_total', '>', (string) config('billing.eway_bill_above')));
        $totals = ['count' => (clone $q)->count(), 'amount' => Money::str((string) ((clone $q)->sum('grand_total') ?: '0'))];
        $page = $q->with([...PortalDocument::RELATIONS, 'ewayBill'])->orderByDesc('date')->orderByDesc('id')->paginate(ApiResponse::perPage());
        $file = new EwayBillFile($company);

        return ApiResponse::data($page->getCollection()->map(fn (Voucher $v): array => self::bill($v) + [
            'problems' => $file->problems($v), 'eway_bill' => $v->ewayBill === null ? null : self::details($v->ewayBill),
        ])->all(), self::meta($page) + ['totals' => $totals, 'above' => (string) config('billing.eway_bill_above')]);
    }

    public function store(Request $request, Company $company): JsonResponse
    {
        $data = $request->validate(['voucher_id' => ['required', 'integer']] + EwayBillActions::rules());
        $voucher = Voucher::query()->findOrFail($data['voucher_id']);

        return ApiResponse::data(self::row($this->actions->saveDetails($company, $voucher, $data, $request->user())->load('voucher.party')), status: 201);
    }

    public function file(Request $request, Company $company): Response
    {
        $data = $request->validate(['voucher_ids' => ['required', 'array', 'min:1', 'max:200'], 'voucher_ids.*' => ['integer']]);

        return response($this->actions->file($company, array_map(intval(...), array_values($data['voucher_ids']))), 200, [
            'Content-Type' => 'application/json', 'Content-Disposition' => 'attachment; filename="eway-bills-'.now()->format('Y-m-d-Hi').'.json"',
        ]);
    }

    public function number(Request $request, Company $company, EwayBill $ewayBill): JsonResponse
    {
        $data = $request->validate(['number' => ['required', 'string', 'max:20'], 'generated_at' => ['nullable', 'date'], 'valid_until' => ['nullable', 'date']]);

        return ApiResponse::data(self::row($this->actions->recordNumber($ewayBill, $data['number'], $data['generated_at'] ?? null, $data['valid_until'] ?? null)->load('voucher.party')));
    }

    public function cancel(Request $request, Company $company, EwayBill $ewayBill): JsonResponse
    {
        $data = $request->validate(self::cancelRules());

        return ApiResponse::data(self::row($this->actions->cancel($ewayBill, (int) $data['reason'], $data['note'] ?? null, $data['cancelled_at'] ?? null)->load('voucher.party')));
    }

    public function pdf(Company $company, EwayBill $ewayBill, EwayBillPdf $pdf): Response
    {
        abort_if($ewayBill->number === null, 404);

        return $pdf->render($company, $ewayBill)->stream('eway-bill-'.$ewayBill->number.'.pdf');
    }

    /** @return array<string, list<string>> */
    public static function cancelRules(): array
    {
        return ['reason' => ['required', 'in:'.implode(',', array_keys(EwayBill::CANCEL_REASONS))], 'note' => ['nullable', 'string', 'max:100'], 'cancelled_at' => ['nullable', 'date']];
    }

    /** @return array<string, mixed> */
    public static function bill(Voucher $v): array
    {
        return [
            'voucher_id' => $v->id, 'voucher_type' => $v->voucher_type->value, 'voucher_number' => $v->voucher_number, 'date' => $v->date->toDateString(),
            'party_name' => $v->billing_name ?? $v->party->name ?? 'Cash', 'gstin' => $v->billing_gstin ?: $v->party?->gstin, 'grand_total' => $v->grand_total,
        ];
    }

    /** @return array<string, mixed> */
    private static function row(EwayBill $e): array
    {
        return self::details($e) + self::bill($e->voucher);
    }

    /** @return array<string, mixed> */
    private static function details(EwayBill $e): array
    {
        return $e->only(['id', 'status', 'number', 'sub_type', 'sub_type_text', 'transport_mode', 'distance_km', 'transporter_id', 'transporter_name', 'transport_doc_no', 'vehicle_no', 'vehicle_type', 'cancel_reason', 'cancel_note'])
            + ['transport_doc_date' => $e->transport_doc_date?->toDateString(), 'generated_at' => $e->generated_at?->toIso8601String(), 'valid_until' => $e->valid_until?->toIso8601String(), 'cancelled_at' => $e->cancelled_at?->toIso8601String()];
    }

    /** @param LengthAwarePaginator<int, covariant \Illuminate\Database\Eloquent\Model> $p @return array<string, int> */
    public static function meta($p): array
    {
        return ['current_page' => $p->currentPage(), 'last_page' => $p->lastPage(), 'per_page' => $p->perPage(), 'total' => $p->total()];
    }
}
