<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Actions\Masters\CompanyActions;
use App\Http\Controllers\Controller;
use App\Http\Resources\ApiResponse;
use App\Http\Resources\CompanyResource;
use App\Models\Company;
use App\Pdf\InvoiceDesigns;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response;

final class CompanyController extends Controller
{
    public function __construct(private readonly CompanyActions $actions) {}

    /** @return array<string, mixed> */
    public static function rules(bool $creating = true): array
    {
        return [
            'name' => [$creating ? 'required' : 'sometimes', 'string', 'max:150'],
            'address' => ['nullable', 'string', 'max:500'],
            'city' => ['nullable', 'string', 'max:100'],
            'state_id' => [$creating ? 'required' : 'sometimes', 'integer', 'exists:states,id'],
            'pincode' => ['nullable', 'digits:6'],
            'gstin' => ['nullable', 'string', 'size:15'],
            'pan' => ['nullable', 'string', 'size:10'],
            'mobile' => ['nullable', 'regex:/^[6-9]\d{9}$/'],
            'email' => ['nullable', 'email'],
            'gst_registration_type' => ['nullable', Rule::in(['regular', 'unregistered'])],
            'books_begin_date' => $creating ? ['nullable', 'date'] : ['prohibited'],
            'is_active' => ['nullable', 'boolean'],
            'settings' => ['nullable', 'array'],
        ];
    }

    public function index(Request $request): JsonResponse
    {
        $companies = Company::query()->with('state')->where('account_id', $request->user()->account_id)->orderBy('name')->get();

        return ApiResponse::data(CompanyResource::collection($companies)->resolve());
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate(self::rules());
        $company = $this->actions->create($request->user()->account, $data);

        return ApiResponse::data(new CompanyResource($company->load('state')), status: 201);
    }

    public function show(Company $company): JsonResponse
    {
        return ApiResponse::data(new CompanyResource($company->load('state')));
    }

    public function update(Request $request, Company $company): JsonResponse
    {
        $data = $request->validate(self::rules(false));

        return ApiResponse::data(new CompanyResource($this->actions->update($company, $data)->load('state')));
    }

    public function destroy(Company $company): JsonResponse
    {
        $this->actions->delete($company);

        return response()->json(null, 204);
    }

    public function logo(Request $request, Company $company): JsonResponse
    {
        $request->validate(['logo' => ['required', 'file', 'mimes:png,jpg,jpeg,webp', 'max:'.config('billing.logo_max_kb')]]);

        return ApiResponse::data(new CompanyResource($this->actions->storeLogo($company, $request->file('logo'))->load('state')));
    }

    public function showLogo(Company $company): Response
    {
        abort_if(empty($company->logo_path) || ! Storage::disk('local')->exists($company->logo_path), 404);

        return Storage::disk('local')->response($company->logo_path, null, ['Cache-Control' => 'private, max-age=86400']);
    }

    public function settings(Company $company): JsonResponse
    {
        return ApiResponse::data(array_merge(config('billing.default_settings'), $company->settings ?? [], [
            'gst_registration_type' => $company->gst_registration_type,
            'invoice_qr_url' => self::qrUrl($company),
        ]));
    }

    /** Payment QR image for invoices (T-075). Multipart field `qr`. */
    public function storeQr(Request $request, Company $company): JsonResponse
    {
        $request->validate(['qr' => ['required', 'file', 'mimes:png,jpg,jpeg,webp', 'max:'.config('billing.logo_max_kb')]]);
        $company = $this->actions->storeLogo($company, $request->file('qr'), 'invoice_qr_path');

        return ApiResponse::data(['invoice_qr_url' => self::qrUrl($company)], message: 'QR code saved.');
    }

    public function destroyQr(Company $company): JsonResponse
    {
        $this->actions->removeImage($company, 'invoice_qr_path');

        return ApiResponse::data(['invoice_qr_url' => null], message: 'QR code removed.');
    }

    public function showQr(Company $company): Response
    {
        abort_if(empty($company->invoice_qr_path) || ! Storage::disk('local')->exists($company->invoice_qr_path), 404);

        return Storage::disk('local')->response($company->invoice_qr_path, null, ['Cache-Control' => 'private, max-age=86400']);
    }

    public static function qrUrl(Company $company): ?string
    {
        return $company->invoice_qr_path ? route('api.company.qr', ['company' => $company->id, 'v' => md5((string) $company->invoice_qr_path)]) : null;
    }

    public function updateSettings(Request $request, Company $company): JsonResponse
    {
        $data = $request->validate([
            'round_off' => ['sometimes', 'boolean'],
            'allow_negative_stock' => ['sometimes', 'boolean'],
            'rates_include_tax' => ['sometimes', 'boolean'],
            'invoice_template' => ['sometimes', Rule::in(InvoiceDesigns::codes())],
            'invoice_copies' => ['sometimes', 'array'],
            'invoice_terms' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'show_discount_column' => ['sometimes', 'boolean'],
            'bank_details' => ['sometimes', 'nullable', 'string', 'max:500'],
            'upi_id' => ['sometimes', 'nullable', 'string', 'max:100'],
            'whatsapp_message' => ['sometimes', 'nullable', 'string', 'max:500'],
            'signatory' => ['sometimes', 'nullable', 'string', 'max:100'],
            'show_hsn' => ['sometimes', 'boolean'],
            'default_sales_ledger_id' => ['sometimes', 'nullable', 'integer', Rule::exists('ledgers', 'id')->where('company_id', $company->id)],
            'default_purchase_ledger_id' => ['sometimes', 'nullable', 'integer', Rule::exists('ledgers', 'id')->where('company_id', $company->id)],
            // Company column, accepted here too so the app's GST settings screen can save in one call.
            'gst_registration_type' => ['sometimes', Rule::in(['regular', 'unregistered'])],
        ]);
        if (array_key_exists('gst_registration_type', $data)) {
            $this->actions->update($company, ['gst_registration_type' => $data['gst_registration_type']]);
            unset($data['gst_registration_type']);
        }

        $company = $this->actions->updateSettings($company, $data);

        return ApiResponse::data(array_merge(config('billing.default_settings'), $company->settings ?? [], ['gst_registration_type' => $company->gst_registration_type]));
    }
}
