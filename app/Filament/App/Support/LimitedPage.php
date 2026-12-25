<?php

declare(strict_types=1);

namespace App\Filament\App\Support;

use App\Domain\Access\Access;

/** A panel page that opens only for roles with the permission (module 30); it is left out of the menu for others. */
trait LimitedPage
{
    /** Permission that opens the page, see Permissions. */
    abstract public static function roleNeeds(): string;

    public static function canAccess(): bool
    {
        return Access::can(static::roleNeeds());
    }
}
