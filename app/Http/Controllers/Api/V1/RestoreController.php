<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Actions\Backup\RestoreActions;
use App\Http\Controllers\Controller;
use App\Http\Resources\ApiResponse;
use App\Models\Company;
use App\Models\Import;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Restore of a backup ZIP as a new company (module 20, T-244): upload, confirm the name, then poll. */
final class RestoreController extends Controller
{
    public function __construct(private readonly RestoreActions $actions) {}

    public function store(Request $request, Company $company): JsonResponse
    {
        $request->validate(['file' => ['required', 'file', 'extensions:zip', 'max:'.config('billing.restore_max_kb')]]);
        $path = $request->file('file')->storeAs('imports/'.$company->id, bin2hex(random_bytes(12)).'.zip', 'local');

        return ApiResponse::data($this->actions->toArray($this->actions->check($request->user(), (string) $path)), status: 201);
    }

    public function start(Request $request, Company $company, int $restore): JsonResponse
    {
        $data = $request->validate(['name' => ['required', 'string', 'max:200']]);

        return ApiResponse::data($this->actions->toArray($this->actions->start($this->find($restore), $request->user(), $data['name'])), status: 202);
    }

    public function show(Company $company, int $restore): JsonResponse
    {
        return ApiResponse::data($this->actions->toArray($this->find($restore)));
    }

    private function find(int $id): Import
    {
        return Import::query()->where('type', RestoreActions::TYPE)->findOrFail($id);
    }
}
