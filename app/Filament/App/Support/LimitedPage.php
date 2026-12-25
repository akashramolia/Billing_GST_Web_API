<?php

declare(strict_types=1);

namespace App\Filament\App\Support;

use App\Domain\Access\Access;

/** A panel page that opens only for roles with the permission (module 30) and plans with the feature (module 32); it is left out of the menu for others. */
trait LimitedPage
{
    /** Permission that opens the page, see Permissions. */
    abstract public static function roleNeeds(): string;

    /** Feature of the plan the page belongs to (Features::ALL); null = in every plan. */
    public static function planFeature(): ?string
    {
        return null;
    }

    public static function canAccess(): bool
    {
        return Access::can(static::roleNeeds()) && Access::has(static::planFeature());
    }
}
