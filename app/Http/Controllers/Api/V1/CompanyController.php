<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Actions\Masters\CompanyActions;
use App\Domain\Exceptions\DomainException;
use App\Domain\Saas\PlanGate;
use App\Http\Controllers\Controller;
use App\Http\Resources\ApiResponse;
use App\Http\Resources\CompanyResource;
use App\Models\Company;
use App\Models\User;
use App\Pdf\InvoiceDesigns;
use App\Pdf\LedgerPdf;
use App\Pdf\UpiQr;
use App\Support\Tenancy\CurrentCompany;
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
        /** @var User $user */
        $user = $request->user();
        $companies = $user->accessibleCompanies()->with(['state', 'account.plan'])->orderBy('name')->get();

        // The same for all companies of a subscriber.
        $access = $companies->unique('account_id')->mapWithKeys(fn (Company $c): array => [$c->account_id => self::access($c, $user)]);

        return ApiResponse::data($companies->map(fn (Company $company): array => (new CompanyResource($company))->resolve() + [
            'business_name' => $company->account?->name,
            'access' => $access[$company->account_id],
        ])->all());
    }

    /** @return array<string, mixed> what the user may do in the company, and what its subscriber does not have */
    private static function access(Company $company, User $user): array
    {
        return app(CurrentCompany::class)->runAs($company, fn (): array => AuthController::access($user)
            + ['unavailable' => $company->account !== null ? app(PlanGate::class)->hiddenInApp($company->account) : []]);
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
        ]));
    }

    /** App versions before T-265 still show an upload button; tell them what replaced it. */
    public function storeQr(): never
    {
        throw new DomainException('QR images are no longer uploaded. Enter your UPI ID in Invoice design and every bill prints its own QR.', 'VALIDATION_FAILED');
    }

    public function updateSettings(Request $request, Company $company): JsonResponse
    {
        $data = $request->validate([
            'round_off' => ['sometimes', 'boolean'],
            'allow_negative_stock' => ['sometimes', 'boolean'],
            'rates_include_tax' => ['sometimes', 'boolean'],
            'invoice_template' => ['sometimes', Rule::in(InvoiceDesigns::codes())],
            'ledger_print_style' => ['sometimes', Rule::in(LedgerPdf::codes())],
            'invoice_copies' => ['sometimes', 'array'],
            'invoice_terms' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'show_discount_column' => ['sometimes', 'boolean'],
            'bank_details' => ['sometimes', 'nullable', 'string', 'max:500'],
            'upi_id' => ['sometimes', 'nullable', 'string', 'max:100', 'regex:'.UpiQr::UPI_ID_PATTERN],
            'whatsapp_message' => ['sometimes', 'nullable', 'string', 'max:500'],
            'signatory' => ['sometimes', 'nullable', 'string', 'max:100'],
            'show_hsn' => ['sometimes', 'boolean'],
            'default_sales_ledger_id' => ['sometimes', 'nullable', 'integer', Rule::exists('ledgers', 'id')->where('company_id', $company->id)],
            'default_purchase_ledger_id' => ['sometimes', 'nullable', 'integer', Rule::exists('ledgers', 'id')->where('company_id', $company->id)],
            // Company column, accepted here too so the app's GST settings screen can save in one call.
            'gst_registration_type' => ['sometimes', Rule::in(['regular', 'unregistered'])],
        ], ['upi_id.regex' => UpiQr::UPI_ID_MESSAGE]);
        if (array_key_exists('gst_registration_type', $data)) {
            $this->actions->update($company, ['gst_registration_type' => $data['gst_registration_type']]);
            unset($data['gst_registration_type']);
        }

        $company = $this->actions->updateSettings($company, $data);

        return ApiResponse::data(array_merge(config('billing.default_settings'), $company->settings ?? [], ['gst_registration_type' => $company->gst_registration_type]));
    }
}
