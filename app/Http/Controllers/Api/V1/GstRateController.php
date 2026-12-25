<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Actions\Masters\GstRateActions;
use App\Http\Controllers\Controller;
use App\Http\Resources\ApiResponse;
use App\Models\Company;
use App\Models\GstRate;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** GST tax masters of a company (T-246). */
final class GstRateController extends Controller
{
    public function __construct(private readonly GstRateActions $actions) {}

    public function index(Request $request, Company $company): JsonResponse
    {
        $rows = GstRate::query()->when($request->boolean('active'), fn ($q) => $q->where('is_active', true))->orderBy('rate')->get();

        return ApiResponse::data($rows->map(self::row(...))->all(), ['totals' => ['count' => $rows->count()]]);
    }

    public function store(Request $request, Company $company): JsonResponse
    {
        return ApiResponse::data(self::row($this->actions->save($this->input($request, 'required'))), status: 201);
    }

    public function update(Request $request, Company $company, GstRate $gstRate): JsonResponse
    {
        return ApiResponse::data(self::row($this->actions->save($this->input($request, 'sometimes'), $gstRate)));
    }

    public function destroy(Company $company, GstRate $gstRate): JsonResponse
    {
        $this->actions->delete($gstRate);

        return response()->json(null, 204);
    }

    /** @return array{rate?: string, name?: string|null, is_active?: bool} */
    private function input(Request $request, string $presence): array
    {
        return $request->validate([
            'rate' => [$presence, 'required', 'decimal:0,2', 'min:0', 'max:100'],
            'name' => ['nullable', 'string', 'max:100'],
            'is_active' => ['sometimes', 'boolean'],
        ]);
    }

    /** @return array{id: int, rate: string, name: string|null, is_active: bool} */
    private static function row(GstRate $r): array
    {
        return ['id' => $r->id, 'rate' => (string) $r->rate, 'name' => $r->name, 'is_active' => $r->is_active];
    }
}
