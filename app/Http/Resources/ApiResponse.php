<?php

declare(strict_types=1);

namespace App\Http\Resources;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\JsonResource;

/** Envelope helpers: {data, meta} (modules/22-rest-api.md §2). */
final class ApiResponse
{
    /**
     * @param  class-string<JsonResource>  $resource
     * @param  array<string, mixed>|null  $totals  totals over the whole filtered result (T-106), sent as meta.totals
     */
    public static function paginated(LengthAwarePaginator $page, string $resource, ?array $totals = null): JsonResponse
    {
        return response()->json([
            'data' => $resource::collection(collect($page->items()))->resolve(),
            'meta' => [
                'current_page' => $page->currentPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
                'last_page' => $page->lastPage(),
            ] + ($totals !== null ? ['totals' => $totals] : []),
        ]);
    }

    /** @param array<string, mixed> $meta */
    public static function data(mixed $data, array $meta = [], int $status = 200, ?string $message = null): JsonResponse
    {
        if ($data instanceof JsonResource) {
            $data = $data->resolve();
        }

        return response()->json(array_filter(['data' => $data, 'meta' => $meta ?: null, 'message' => $message], fn ($v) => $v !== null), $status);
    }

    public static function perPage(): int
    {
        $n = (int) request()->integer('per_page', (int) config('billing.api.per_page_default'));

        return max(1, min($n, (int) config('billing.api.per_page_max')));
    }
}
