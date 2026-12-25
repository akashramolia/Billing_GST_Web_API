<?php

declare(strict_types=1);

namespace App\Domain\Access;

use App\Domain\Saas\Features;
use App\Domain\Saas\PlanGate;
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

    /** Is the feature (a key of Features::ALL) part of the plan of the subscriber whose company is open? No feature = in every plan. */
    public static function has(?string $feature): bool
    {
        if ($feature === null) {
            return true;
        }
        $user = auth()->user();

        $account = $user instanceof User ? $user->contextAccount() : null;

        return $account !== null && app(PlanGate::class)->allows($account, $feature);
    }

    /** May this person open the report: allowed by the role and part of the plan. */
    public static function report(string $key): bool
    {
        return self::can(Permissions::report($key)) && self::has(Features::report($key));
    }

    public static function owner(): bool
    {
        return self::can(Permissions::OWNER);
    }
}
