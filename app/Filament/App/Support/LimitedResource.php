<?php

declare(strict_types=1);

namespace App\Filament\App\Support;

use App\Domain\Access\Access;
use App\Domain\Access\Permissions;
use Illuminate\Auth\Access\Response;
use Illuminate\Database\Eloquent\Model;
use UnitEnum;

/**
 * A panel resource that follows the user's role (module 30). The resource says which area it belongs to in roleArea();
 * the menu, the pages and Filament's own New / Edit / Delete buttons then ask here. Custom actions that change
 * something need ->visible(fn () => static::may('edit')), which also stops them from being called.
 */
trait LimitedResource
{
    /** A key of Permissions::AREAS, or Permissions::OWNER. */
    abstract public static function roleArea(): string;

    /** @param string $action view, create, edit or delete */
    public static function may(string $action): bool
    {
        $area = static::roleArea();
        if ($area === Permissions::OWNER) {
            return Access::owner();
        }

        return Access::can($area.'.'.(Permissions::AREAS[$area]['actions'] === ['use'] ? 'use' : $action));
    }

    public static function getAuthorizationResponse(string|UnitEnum $action, ?Model $record = null): Response
    {
        $allowed = static::may(match ($action) {
            'viewAny', 'view' => 'view',
            'create', 'replicate' => 'create',
            'update', 'reorder' => 'edit',
            default => 'delete',
        });

        return $allowed ? Response::allow() : Response::deny("Your role doesn't allow this.");
    }
}
