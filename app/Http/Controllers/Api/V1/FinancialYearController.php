<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Domain\Accounting\CompanyProvisioner;
use App\Domain\Exceptions\DomainException;
use App\Http\Controllers\Controller;
use App\Http\Resources\ApiResponse;
use App\Models\Company;
use App\Models\FinancialYear;
use App\Models\Voucher;
use App\Models\VoucherSeries;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class FinancialYearController extends Controller
{
    /** @return array<string, mixed> */
    public static function fy(FinancialYear $fy): array
    {
        return ['id' => $fy->id, 'label' => $fy->label, 'start_date' => $fy->start_date->toDateString(), 'end_date' => $fy->end_date->toDateString(), 'is_locked' => $fy->is_locked];
    }

    public function index(Company $company): JsonResponse
    {
        return ApiResponse::data(FinancialYear::query()->orderByDesc('start_date')->get()->map(fn ($fy) => self::fy($fy))->all());
    }

    /** Creates the next FY after the latest one (series copied, numbers reset). */
    public function store(Company $company, CompanyProvisioner $provisioner): JsonResponse
    {
        $latest = FinancialYear::query()->orderByDesc('start_date')->firstOrFail();
        $fy = $provisioner->createFinancialYear($company, CarbonImmutable::parse($latest->end_date)->addDay());

        return ApiResponse::data(self::fy($fy), status: 201);
    }

    public function lock(Company $company, FinancialYear $financialYear): JsonResponse
    {
        $financialYear->update(['is_locked' => true]);

        return ApiResponse::data(self::fy($financialYear));
    }

    public function unlock(Company $company, FinancialYear $financialYear): JsonResponse
    {
        $financialYear->update(['is_locked' => false]);

        return ApiResponse::data(self::fy($financialYear));
    }

    /** @return array<string, mixed> */
    public static function series(VoucherSeries $s): array
    {
        return [
            'id' => $s->id, 'financial_year_id' => $s->financial_year_id, 'voucher_type' => $s->voucher_type->value, 'name' => $s->name,
            'prefix' => $s->prefix, 'suffix' => $s->suffix, 'next_number' => $s->next_number, 'padding' => $s->padding,
            'is_default' => $s->is_default, 'preview' => $s->preview(),
        ];
    }

    public function seriesIndex(Request $request, Company $company): JsonResponse
    {
        $q = VoucherSeries::query()->orderBy('voucher_type')->orderBy('name')
            ->when($request->filled('financial_year_id'), fn ($q) => $q->where('financial_year_id', $request->integer('financial_year_id')))
            ->when($request->filled('voucher_type'), fn ($q) => $q->where('voucher_type', $request->string('voucher_type')->toString()));

        return ApiResponse::data($q->get()->map(fn ($s) => self::series($s))->all());
    }

    public function seriesStore(Request $request, Company $company): JsonResponse
    {
        $data = $request->validate([
            'financial_year_id' => ['required', 'integer'],
            'voucher_type' => ['required', 'in:sales,purchase,receipt,payment,journal,credit_note,debit_note'],
            'name' => ['required', 'string', 'max:50'],
            'prefix' => ['nullable', 'string', 'max:20'],
            'suffix' => ['nullable', 'string', 'max:20'],
            'next_number' => ['nullable', 'integer', 'min:1'],
            'padding' => ['nullable', 'integer', 'min:1', 'max:8'],
            'is_default' => ['nullable', 'boolean'],
        ]);
        FinancialYear::query()->findOrFail($data['financial_year_id']);
        $s = VoucherSeries::query()->create(['prefix' => '', 'suffix' => '', 'next_number' => 1, 'padding' => 4, 'is_default' => false] + array_filter($data, fn ($v) => $v !== null));
        $this->ensureSingleDefault($s);

        return ApiResponse::data(self::series($s), status: 201);
    }

    public function seriesUpdate(Request $request, Company $company, VoucherSeries $series): JsonResponse
    {
        $data = $request->validate([
            'name' => ['sometimes', 'string', 'max:50'],
            'prefix' => ['sometimes', 'nullable', 'string', 'max:20'],
            'suffix' => ['sometimes', 'nullable', 'string', 'max:20'],
            'next_number' => ['sometimes', 'integer', 'min:1'],
            'padding' => ['sometimes', 'integer', 'min:1', 'max:8'],
            'is_default' => ['sometimes', 'boolean'],
        ]);
        if (isset($data['next_number']) && Voucher::query()->where('series_id', $series->id)->where('number_seq', '>=', $data['next_number'])->exists()) {
            throw new DomainException('Next number must be higher than numbers already used.', 'VALIDATION_FAILED');
        }
        $series->fill(array_map(fn ($v) => $v ?? '', $data))->save();
        $this->ensureSingleDefault($series);

        return ApiResponse::data(self::series($series));
    }

    private function ensureSingleDefault(VoucherSeries $s): void
    {
        if ($s->is_default) {
            VoucherSeries::query()->where('financial_year_id', $s->financial_year_id)->where('voucher_type', $s->voucher_type->value)
                ->whereKeyNot($s->id)->update(['is_default' => false]);
        }
    }
}
