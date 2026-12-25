<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Actions\Gst\EInvoiceActions;
use App\Domain\Gst\Portal\EInvoiceAnswer;
use App\Domain\Gst\Portal\EInvoiceFile;
use App\Domain\Gst\Portal\PortalDocument;
use App\Http\Controllers\Controller;
use App\Http\Resources\ApiResponse;
use App\Models\Company;
use App\Models\EInvoice;
use App\Models\Voucher;
use App\Support\Money;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** E-invoices (module 28). The register is the report `e-invoice-register`. */
final class EInvoiceController extends Controller
{
    public function __construct(private readonly EInvoiceActions $actions) {}

    public function index(Request $request, Company $company): JsonResponse
    {
        $request->validate(['status' => ['nullable', 'in:'.implode(',', array_keys(EInvoice::STATUS))]]);
        $q = EInvoice::query()->when($request->filled('status'), fn ($q) => $q->where('status', $request->string('status')->toString()));
        $totals = ['count' => (clone $q)->count(), 'amount' => Money::str((string) (Voucher::query()->whereIn('id', (clone $q)->select('voucher_id'))->sum('grand_total') ?: '0'))];
        $page = $q->with('voucher.party')->orderByDesc('id')->paginate(ApiResponse::perPage());

        return ApiResponse::data($page->getCollection()->map(self::row(...))->all(), EwayBillController::meta($page) + ['totals' => $totals]);
    }

    /** Bills and credit notes to registered buyers without an IRN. */
    public function pending(Company $company): JsonResponse
    {
        $q = Voucher::query()->whereIn('id', EInvoiceActions::candidates()->select('id'));
        $totals = ['count' => (clone $q)->count(), 'amount' => Money::str((string) ((clone $q)->sum('grand_total') ?: '0'))];
        $page = $q->with(PortalDocument::RELATIONS)->orderByDesc('date')->orderByDesc('id')->paginate(ApiResponse::perPage());
        $file = new EInvoiceFile($company);

        return ApiResponse::data($page->getCollection()->map(fn (Voucher $v): array => EwayBillController::bill($v) + ['problems' => $file->problems($v)])->all(), EwayBillController::meta($page) + ['totals' => $totals]);
    }

    public function store(Request $request, Company $company): JsonResponse
    {
        $data = $request->validate([
            'voucher_id' => ['required', 'integer'], 'irn' => ['required_without:signed_qr', 'nullable', 'string', 'max:80'], 'ack_no' => ['nullable', 'string', 'max:20'],
            'ack_at' => ['nullable', 'date'], 'signed_qr' => ['nullable', 'string', 'max:5000'],
        ]);
        $voucher = Voucher::query()->findOrFail($data['voucher_id']);
        $answer = EInvoiceAnswer::make($data['irn'] ?? '', $data['ack_no'] ?? null, $data['ack_at'] ?? null, $data['signed_qr'] ?? null);

        return ApiResponse::data(self::row($this->actions->record($company, $voucher, $answer, $request->user())->load('voucher.party')), status: 201);
    }

    public function file(Request $request, Company $company): Response
    {
        $data = $request->validate(['voucher_ids' => ['required', 'array', 'min:1', 'max:200'], 'voucher_ids.*' => ['integer']]);

        return response($this->actions->file($company, array_map(intval(...), array_values($data['voucher_ids']))), 200, [
            'Content-Type' => 'application/json', 'Content-Disposition' => 'attachment; filename="e-invoices-'.now()->format('Y-m-d-Hi').'.json"',
        ]);
    }

    /** The portal's answer file: {added, skipped: [text]}. */
    public function import(Request $request, Company $company): JsonResponse
    {
        $request->validate(['file' => ['required', 'file', 'max:'.config('billing.import_max_kb')]]);

        return ApiResponse::data($this->actions->import($company, (string) $request->file('file')->get(), $request->user()));
    }

    public function cancel(Request $request, Company $company, EInvoice $eInvoice): JsonResponse
    {
        $data = $request->validate(EwayBillController::cancelRules());

        return ApiResponse::data(self::row($this->actions->cancel($eInvoice, (int) $data['reason'], $data['note'] ?? null, $data['cancelled_at'] ?? null)->load('voucher.party')));
    }

    /** @return array<string, mixed> */
    private static function row(EInvoice $e): array
    {
        return $e->only(['id', 'status', 'irn', 'ack_no', 'cancel_reason', 'cancel_note'])
            + ['ack_at' => $e->ack_at->toIso8601String(), 'cancelled_at' => $e->cancelled_at?->toIso8601String(), 'has_qr' => $e->signed_qr !== null] + EwayBillController::bill($e->voucher);
    }
}
