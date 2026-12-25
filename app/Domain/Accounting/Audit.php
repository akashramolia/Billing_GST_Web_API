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

        if ($model instanceof User && $model->account_id !== null && ! $model->isOwner()) {
            $data['companies'] = $model->assignedCompanies()->pluck('name')->implode(', ');
        }

        return $data;
    }

    /** The signed-in user (web session or API token), if any. */
    public static function actor(): ?User
    {
        $user = auth()->user();

        return $user instanceof User ? $user : null;
    }

    /**
     * Logs a master save (T-140): "created" for a new record, "updated" only when a field really changed.
     *
     * @param  array<string, mixed>|null  $before  snapshot taken before the save, null for a new record
     */
    public static function saved(Model $model, ?array $before): void
    {
        if ($before === null) {
            self::log($model, 'created', null, self::actor());

            return;
        }
        if ((new AuditTrail)->changes($before, self::snapshot($model)) === []) {
            return;
        }
        self::log($model, 'updated', $before, self::actor());
    }

    /** Logs a master delete; call it before the row is removed. */
    public static function deleted(Model $model): void
    {
        self::log($model, 'deleted', self::snapshot($model), self::actor());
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
