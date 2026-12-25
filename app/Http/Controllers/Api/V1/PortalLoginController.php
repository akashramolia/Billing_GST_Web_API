<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Actions\Gst\PortalLoginActions;
use App\Domain\Saas\Features;
use App\Http\Controllers\Controller;
use App\Http\Resources\ApiResponse;
use App\Models\Company;
use App\Models\PortalLogin;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Login details of the e-way bill and e-invoice portals (module 28); the password is never sent back. */
final class PortalLoginController extends Controller
{
    public function __construct(private readonly PortalLoginActions $actions) {}

    public function index(Company $company): JsonResponse
    {
        $saved = PortalLogin::query()->get()->keyBy('service');

        return ApiResponse::data(array_map(fn (string $s): array => PortalLoginActions::present($s, $saved->get($s)), Features::portals()), ['totals' => ['count' => $saved->count()]]);
    }

    public function update(Request $request, Company $company, string $service): JsonResponse
    {
        $data = $request->validate(['username' => ['required', 'string', 'max:100'], 'password' => ['required', 'string', 'max:200']]);

        return ApiResponse::data(PortalLoginActions::present($service, $this->actions->save($service, $data['username'], $data['password'], $request->user())));
    }

    public function destroy(Company $company, string $service): JsonResponse
    {
        $this->actions->remove($service);

        return response()->json(null, 204);
    }
}
