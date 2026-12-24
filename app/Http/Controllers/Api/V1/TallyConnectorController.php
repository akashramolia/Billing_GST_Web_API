<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Domain\TallySync\Connector;
use App\Http\Controllers\Controller;
use App\Http\Resources\ApiResponse;
use App\Models\TallyConnection;
use App\Models\TallyTask;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** API of the Windows connector that runs next to Tally (module 24). */
final class TallyConnectorController extends Controller
{
    public function __construct(private readonly Connector $connector) {}

    public function pair(Request $request): JsonResponse
    {
        $data = $request->validate(['code' => ['required', 'string', 'max:20'], 'device' => ['required', 'string', 'max:255'], 'version' => ['required', 'string', 'max:50']]);
        [$token, $company] = $this->connector->pair($data['code'], $data['device'], $data['version']);

        return ApiResponse::data(['token' => $token, 'company' => $company->name]);
    }

    public function poll(Request $request): JsonResponse
    {
        $data = $request->validate([
            'version' => ['nullable', 'string', 'max:50'],
            'tally' => ['required', 'boolean'],
            'companies' => ['present', 'array', 'max:50'],
            'companies.*.name' => ['required', 'string', 'max:255'],
            'companies.*.guid' => ['required', 'string', 'max:100'],
        ]);

        return ApiResponse::data($this->connector->poll($this->connection($request), $data));
    }

    /** Body: gzip XML for a read; JSON {error} when it failed; JSON {parts} for entries sent to Tally. */
    public function result(Request $request, int $id): JsonResponse
    {
        $connection = $this->connection($request);
        $task = $connection->tasks()->findOrFail($id);
        // An answer that comes twice, or after the user started over, changes nothing.
        if ($task->status !== TallyTask::SENT) {
            return ApiResponse::data(['ok' => true]);
        }
        if ($request->header('Content-Type') === 'application/gzip') {
            abort_unless($task->op === TallyTask::EXPORT, 422);
            $this->connector->exported($connection, $task, $request->getContent(true));

            return ApiResponse::data(['ok' => true]);
        }
        $data = $request->validate([
            'error' => ['nullable', 'string', 'max:5000'],
            'parts' => ['required_without:error', 'array', 'max:5'],
            'parts.*.line_errors' => ['nullable', 'array', 'max:50'],
            'parts.*.line_errors.*' => ['string', 'max:2000'],
            ...array_fill_keys(array_map(fn ($k) => 'parts.*.'.$k, ['created', 'altered', 'cancelled', 'combined', 'ignored', 'errors', 'exceptions', 'last_voucher_id']), ['nullable', 'integer', 'min:0']),
        ]);
        if (! empty($data['error'])) {
            $this->connector->failed($connection, $task, $data['error']);
        } else {
            abort_unless($task->op === TallyTask::IMPORT, 422);
            $this->connector->imported($connection, $task, $data['parts']);
        }

        return ApiResponse::data(['ok' => true]);
    }

    private function connection(Request $request): TallyConnection
    {
        return $request->attributes->get('tally_connection');
    }
}
