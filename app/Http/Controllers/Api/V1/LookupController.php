<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Domain\Gst\GstinValidator;
use App\Domain\Gst\Lookup\GstinLookup;
use App\Http\Controllers\Controller;
use App\Http\Resources\ApiResponse;
use App\Models\State;
use App\Models\Unit;
use App\Pdf\InvoiceDesigns;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class LookupController extends Controller
{
    public function states(): JsonResponse
    {
        return ApiResponse::data(State::query()->orderBy('name')->get()->map(fn (State $s) => [
            'id' => $s->id, 'name' => $s->name, 'gst_code' => $s->gst_code, 'is_ut' => $s->is_ut,
        ])->all());
    }

    public function units(): JsonResponse
    {
        return ApiResponse::data(Unit::withoutGlobalScopes()->whereNull('company_id')->orderBy('code')->get()->map(fn (Unit $u) => [
            'id' => $u->id, 'code' => $u->code, 'name' => $u->name, 'uqc' => $u->uqc, 'decimals' => $u->decimals, 'is_global' => true,
        ])->all());
    }

    public function gstRates(): JsonResponse
    {
        return ApiResponse::data(array_map(fn ($r) => number_format((float) $r, 2, '.', ''), config('billing.gst_rates')));
    }

    public function invoiceTemplates(): JsonResponse
    {
        return ApiResponse::data(array_map(fn (string $code, array $d) => ['code' => $code, 'name' => $d[0], 'paper' => $d[3]], InvoiceDesigns::codes(), InvoiceDesigns::ALL));
    }

    public function validateGstin(Request $request): JsonResponse
    {
        $data = $request->validate(['gstin' => ['required', 'string'], 'state_id' => ['nullable', 'integer']]);
        $code = isset($data['state_id']) ? State::query()->whereKey($data['state_id'])->value('gst_code') : null;
        $gstin = (string) GstinValidator::normalize($data['gstin']);
        $errors = GstinValidator::errors($gstin, $code);

        return ApiResponse::data([
            'gstin' => $gstin,
            'valid' => $errors === [],
            'errors' => $errors,
            'pan' => $errors === [] ? GstinValidator::panFrom($gstin) : null,
            'state_id' => $errors === [] ? State::query()->where('gst_code', substr($gstin, 0, 2))->value('id') : null,
        ]);
    }

    /** Whether the app should show "Fetch details" beside a GSTIN (T-222). */
    public function gstinLookupStatus(Request $request, GstinLookup $lookup): JsonResponse
    {
        return ApiResponse::data(['available' => $lookup->isAvailable($request->user())]);
    }

    public function fetchGstin(Request $request, GstinLookup $lookup): JsonResponse
    {
        $data = $request->validate(['gstin' => ['required', 'string', 'max:30']]);

        return ApiResponse::data($lookup->fetch($data['gstin'], $request->user()));
    }
}
