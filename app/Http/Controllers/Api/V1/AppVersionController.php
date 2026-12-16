<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\ApiResponse;
use App\Models\AppVersion;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Force update (T-123): public version check + admin CRUD for the app's admin area. */
final class AppVersionController extends Controller
{
    public function check(Request $request): JsonResponse
    {
        $data = $request->validate([
            'platform' => ['required', Rule::in(array_keys(AppVersion::PLATFORMS))],
            'version' => ['required', 'string', 'max:30'],
        ]);

        return ApiResponse::data(AppVersion::check($data['platform'], $data['version']));
    }

    public function index(): JsonResponse
    {
        $latest = collect(array_keys(AppVersion::PLATFORMS))->mapWithKeys(fn (string $p) => [$p => AppVersion::latestFor($p)?->id]);

        return ApiResponse::data(AppVersion::query()->get()
            ->sort(fn (AppVersion $a, AppVersion $b) => ($a->platform <=> $b->platform) ?: version_compare($b->version, $a->version))
            ->values()
            ->map(fn (AppVersion $v) => self::row($v, $latest[$v->platform] === $v->id))->all());
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate(self::rules(null, $request));
        $data['version'] = AppVersion::normalize($data['version']);
        $data['update_required'] = (bool) ($data['update_required'] ?? false);
        $version = AppVersion::query()->create($data);
        activity('admin')->performedOn($version)->causedBy($request->user())->log('app version created');

        return ApiResponse::data(self::row($version, AppVersion::latestFor($version->platform)?->id === $version->id), status: 201);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $version = AppVersion::query()->findOrFail($id);
        $data = $request->validate(self::rules($version, $request));
        if (isset($data['version'])) {
            $data['version'] = AppVersion::normalize($data['version']);
        }
        $version->update($data);
        activity('admin')->performedOn($version)->causedBy($request->user())->withProperties(['update_required' => $version->update_required])->log('app version updated');

        return ApiResponse::data(self::row($version, AppVersion::latestFor($version->platform)?->id === $version->id));
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        $version = AppVersion::query()->findOrFail($id);
        activity('admin')->performedOn($version)->causedBy($request->user())->withProperties($version->only('platform', 'version'))->log('app version deleted');
        $version->delete();

        return response()->json(null, 204);
    }

    /** @return array<string, list<mixed>> */
    private static function rules(?AppVersion $version, Request $request): array
    {
        $req = $version === null ? 'required' : 'sometimes';
        $platform = $request->input('platform', $version?->platform);

        return [
            'platform' => [$req, Rule::in(array_keys(AppVersion::PLATFORMS))],
            'version' => [$req, 'string', 'max:20', 'regex:/^\d+(\.\d+){0,3}(\+\d+)?$/',
                Rule::unique('app_versions', 'version')->where('platform', $platform)->ignore($version?->id)],
            'update_required' => ['sometimes', 'boolean'],
            'store_url' => ['sometimes', 'nullable', 'url:https', 'max:500'],
            'message' => ['sometimes', 'nullable', 'string', 'max:500'],
        ];
    }

    /** @return array<string, mixed> */
    private static function row(AppVersion $v, bool $isLatest): array
    {
        return [
            'id' => $v->id,
            'platform' => $v->platform,
            'version' => $v->version,
            'update_required' => $v->update_required,
            'is_latest' => $isLatest,
            'store_url' => $v->store_url,
            'message' => $v->message,
            'created_at' => $v->created_at?->toIso8601String(),
        ];
    }
}
