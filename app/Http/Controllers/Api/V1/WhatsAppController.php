<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Domain\WhatsApp\Reminders;
use App\Http\Controllers\Controller;
use App\Http\Resources\ApiResponse;
use App\Models\Company;
use App\Models\User;
use App\Models\Voucher;
use App\Models\WhatsAppMessage;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** WhatsApp reminders and the message log (module 33). Settings are on the web only for now. */
final class WhatsAppController extends Controller
{
    /** Sends a payment reminder for one sales bill now. 422 WHATSAPP_REMINDER_REFUSED says why it can't. */
    public function remind(Request $request, Company $company, Voucher $voucher, Reminders $reminders): JsonResponse
    {
        abort_if($voucher->voucher_type->value !== 'sales', 404);
        /** @var User $user */
        $user = $request->user();
        $row = $reminders->send($company, $voucher, $user);

        return ApiResponse::data(self::row($row->load(['ledger', 'voucher'])), status: $row->status === 'sent' ? 201 : 422,
            message: $row->status === 'sent' ? 'Reminder sent.' : (string) $row->error);
    }

    public function index(Request $request, Company $company): JsonResponse
    {
        $request->validate([
            'status' => ['nullable', 'in:'.implode(',', array_keys(WhatsAppMessage::STATUSES))],
            'kind' => ['nullable', 'in:'.implode(',', array_keys(WhatsAppMessage::KINDS))],
            'voucher_id' => ['nullable', 'integer'],
            'ledger_id' => ['nullable', 'integer'],
        ]);
        $q = WhatsAppMessage::query()
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->string('status')->toString()))
            ->when($request->filled('kind'), fn ($q) => $q->where('kind', $request->string('kind')->toString()))
            ->when($request->filled('voucher_id'), fn ($q) => $q->where('voucher_id', $request->integer('voucher_id')))
            ->when($request->filled('ledger_id'), fn ($q) => $q->where('ledger_id', $request->integer('ledger_id')));
        $totals = ['count' => (clone $q)->count()];
        $page = $q->with(['ledger', 'voucher'])->orderByDesc('id')->paginate(ApiResponse::perPage());

        return ApiResponse::data($page->getCollection()->map(self::row(...))->all(), [
            'current_page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total(), 'last_page' => $page->lastPage(),
            'totals' => $totals,
        ]);
    }

    /** @return array<string, mixed> */
    public static function row(WhatsAppMessage $m): array
    {
        return [
            'id' => $m->id,
            'direction' => $m->direction,
            'kind' => $m->kind,
            'kind_label' => WhatsAppMessage::KINDS[$m->kind] ?? $m->kind,
            'phone' => $m->phone,
            'party' => $m->ledger === null ? null : ['id' => $m->ledger->id, 'name' => $m->ledger->name],
            'voucher' => $m->voucher === null ? null : ['id' => $m->voucher->id, 'number' => $m->voucher->voucher_number],
            'body' => $m->body,
            'status' => $m->status,
            'status_label' => WhatsAppMessage::STATUSES[$m->status] ?? $m->status,
            'error' => $m->error,
            'created_at' => $m->created_at?->toIso8601String(),
            'delivered_at' => $m->delivered_at?->toIso8601String(),
            'read_at' => $m->read_at?->toIso8601String(),
        ];
    }
}
