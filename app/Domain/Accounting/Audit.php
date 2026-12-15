<?php

declare(strict_types=1);

namespace App\Domain\Accounting;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;

/** Append-only audit trail (RULES B11) on top of spatie/laravel-activitylog. */
final class Audit
{
    /** @return array<string, mixed> */
    public static function snapshot(Model $model): array
    {
        $data = $model->attributesToArray();
        if (method_exists($model, 'items')) {
            $data['items'] = $model->items()->get()->map->attributesToArray()->all();
        }

        return $data;
    }

    /** @param array<string, mixed>|null $before */
    public static function log(Model $model, string $event, ?array $before, ?User $user): void
    {
        $request = app()->runningInConsole() ? null : request();

        activity('audit')
            ->performedOn($model)
            ->causedBy($user)
            ->event($event)
            ->withProperties([
                'old' => $before,
                'attributes' => $event === 'cancelled' ? ['status' => 'cancelled', 'cancel_reason' => $model->getAttribute('cancel_reason')] : self::snapshot($model),
                'company_id' => $model->getAttribute('company_id'),
                'ip' => $request?->ip(),
                'user_agent' => $request ? substr((string) $request->userAgent(), 0, 255) : null,
            ])
            ->log($event);
    }
}
