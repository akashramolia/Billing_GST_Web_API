<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Domain\Gst\Returns\GstStatementFile;
use App\Http\Controllers\Controller;
use App\Http\Resources\ApiResponse;
use App\Models\Company;
use App\Models\GstStatement;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** GSTR-2A / 2B files from the GST portal (module 27). The comparison itself is the report gstr-2a / gstr-2b. */
final class GstStatementController extends Controller
{
    public function index(Company $company): JsonResponse
    {
        $rows = GstStatement::query()->withCount('lines')->orderByDesc('month')->orderBy('kind')->get();

        return ApiResponse::data($rows->map(fn (GstStatement $s): array => $this->row($s))->all(), [
            'totals' => ['count' => $rows->count(), 'lines' => (int) $rows->sum('lines_count')],
        ]);
    }

    public function store(Request $request, Company $company, GstStatementFile $files): JsonResponse
    {
        $data = $request->validate([
            'kind' => ['required', 'in:2a,2b'],
            'month' => ['nullable', 'date_format:Y-m'],
            'file' => ['required', 'file', 'max:'.config('billing.import_max_kb')],
        ]);
        $file = $request->file('file');
        $statement = $files->store($company, $data['kind'], (string) $file->get(), $file->getClientOriginalName(), $data['month'] ?? null, $request->user());

        return ApiResponse::data($this->row($statement->loadCount('lines')), status: 201);
    }

    public function destroy(Company $company, GstStatement $gstStatement): JsonResponse
    {
        $gstStatement->delete();

        return response()->json(null, 204);
    }

    /** @return array<string, mixed> */
    private function row(GstStatement $s): array
    {
        return ['id' => $s->id, 'kind' => $s->kind, 'month' => $s->month, 'file_name' => $s->file_name, 'lines_count' => (int) $s->getAttribute('lines_count'), 'created_at' => $s->created_at?->toIso8601String()];
    }
}
