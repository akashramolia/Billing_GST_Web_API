<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Domain\Purchases\PurchaseBillImporter;
use App\Http\Controllers\Controller;
use App\Http\Resources\ApiResponse;
use App\Http\Resources\VoucherResource;
use App\Models\Company;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Purchase bill from a supplier's PDF for the app (module 29, T-247): read, check again after changes, save. */
final class PurchaseBillPdfController extends Controller
{
    public function __construct(private readonly PurchaseBillImporter $importer) {}

    public function read(Request $request, Company $company): JsonResponse
    {
        $request->validate(['file' => ['required', 'file', 'mimes:pdf', 'max:'.config('billing.import_max_kb')]]);
        $draft = $this->importer->read($company, (string) $request->file('file')->get());

        return ApiResponse::data($draft, ['check' => $this->importer->check($company, $draft)]);
    }

    public function check(Request $request, Company $company): JsonResponse
    {
        $draft = $this->draft($request);

        return ApiResponse::data($draft, ['check' => $this->importer->check($company, $draft)]);
    }

    public function save(Request $request, Company $company): JsonResponse
    {
        $voucher = $this->importer->save($company, $this->draft($request), $request->user());

        return ApiResponse::data(new VoucherResource($voucher->load(VoucherResource::DETAIL_RELATIONS)), status: $voucher->wasRecentlyCreated ? 201 : 200);
    }

    /** @return array<string, mixed> */
    private function draft(Request $request): array
    {
        $request->validate([
            'client_uuid' => ['required', 'uuid'],
            'supplier' => ['required', 'array'],
            'supplier.name' => ['nullable', 'string', 'max:150'],
            'supplier.gstin' => ['nullable', 'string', 'max:15'],
            'supplier.address' => ['nullable', 'string', 'max:500'],
            'supplier.pincode' => ['nullable', 'string', 'max:6'],
            'bill_no' => ['nullable', 'string', 'max:50'],
            'bill_date' => ['nullable', 'date_format:Y-m-d'],
            'date' => ['nullable', 'date_format:Y-m-d'],
            'items' => ['present', 'array', 'max:500'],
            'items.*.name' => ['nullable', 'string', 'max:150'],
            'items.*.charge' => ['nullable', 'boolean'],
            'items.*.ledger' => ['nullable', 'string', 'max:150'],
            'items.*.unit_id' => ['nullable', 'integer'],
            'items.*.hsn_sac' => ['nullable', 'regex:/^\d{4}(\d{2}(\d{2})?)?$/'],
        ]);

        return PurchaseBillImporter::draft($request->all());
    }
}
