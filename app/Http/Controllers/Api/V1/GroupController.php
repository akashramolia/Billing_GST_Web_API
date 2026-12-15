<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Actions\Masters\GroupActions;
use App\Http\Controllers\Controller;
use App\Http\Resources\ApiResponse;
use App\Http\Resources\GroupResource;
use App\Models\AccountGroup;
use App\Models\Company;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class GroupController extends Controller
{
    public function __construct(private readonly GroupActions $actions) {}

    public function index(Company $company): JsonResponse
    {
        return ApiResponse::data(GroupResource::collection(AccountGroup::query()->orderBy('sort')->orderBy('name')->get())->resolve());
    }

    public function show(Company $company, AccountGroup $group): JsonResponse
    {
        return ApiResponse::data(new GroupResource($group));
    }

    public function store(Request $request, Company $company): JsonResponse
    {
        return ApiResponse::data(new GroupResource($this->actions->save($this->validated($request))), status: 201);
    }

    public function update(Request $request, Company $company, AccountGroup $group): JsonResponse
    {
        return ApiResponse::data(new GroupResource($this->actions->save($this->validated($request), $group)));
    }

    public function destroy(Company $company, AccountGroup $group): JsonResponse
    {
        $this->actions->delete($group);

        return response()->json(null, 204);
    }

    /** @return array<string, mixed> */
    private function validated(Request $request): array
    {
        return $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'parent_id' => ['nullable', 'integer'],
            'nature' => ['nullable', 'in:asset,liability,income,expense'],
            'affects_gross_profit' => ['nullable', 'boolean'],
            'notes' => ['nullable', 'string', 'max:500'],
        ]);
    }
}
