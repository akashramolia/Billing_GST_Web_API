<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Actions\Masters\SalesmanActions;
use App\Http\Controllers\Controller;
use App\Http\Resources\ApiResponse;
use App\Models\Company;
use App\Models\Salesman;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class SalesmanController extends Controller
{
    public function __construct(private readonly SalesmanActions $actions) {}

    public function index(Request $request, Company $company): JsonResponse
    {
        $rows = Salesman::query()->orderBy('name')
            ->when($request->boolean('active'), fn ($q) => $q->where('is_active', true))
            ->when($request->filled('search'), fn ($q) => $q->where('name', 'like', '%'.$request->string('search')->toString().'%'))
            ->get();

        return ApiResponse::data($rows->map(self::row(...))->all(), ['totals' => ['count' => $rows->count()]]);
    }

    public function store(Request $request, Company $company): JsonResponse
    {
        return ApiResponse::data(self::row($this->actions->save($this->input($request))), status: 201);
    }

    public function update(Request $request, Company $company, Salesman $salesman): JsonResponse
    {
        return ApiResponse::data(self::row($this->actions->save($this->input($request), $salesman)));
    }

    public function destroy(Company $company, Salesman $salesman): JsonResponse
    {
        $this->actions->delete($salesman);

        return response()->json(null, 204);
    }

    /** @return array{name: string, mobile?: string|null, is_active?: bool} */
    private function input(Request $request): array
    {
        return $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'mobile' => ['nullable', 'string', 'max:20'],
            'is_active' => ['sometimes', 'boolean'],
        ]);
    }

    /** @return array{id: int, name: string, mobile: string|null, is_active: bool} */
    private static function row(Salesman $s): array
    {
        return ['id' => $s->id, 'name' => $s->name, 'mobile' => $s->mobile, 'is_active' => $s->is_active];
    }
}
