<?php

declare(strict_types=1);

namespace App\Domain\Access;

use App\Models\User;

/** Asks what the signed-in person may do (module 30). Nobody signed in = nothing. */
final class Access
{
    /** @param string $permission "area.action", a Permissions constant, or several joined with "|" of which one is enough */
    public static function can(string $permission): bool
    {
        $user = auth()->user();

        return $user instanceof User && $user->allows($permission);
    }

    public static function owner(): bool
    {
        return self::can(Permissions::OWNER);
    }
}
