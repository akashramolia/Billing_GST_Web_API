<?php

declare(strict_types=1);

namespace App\Domain\Saas;

use App\Models\Account;

/**
 * Single place to ask "may this account do X?" (ARCHITECTURE §5). Free plan has no
 * limits today (D4) but every limited action must call this so paid plans can be added.
 */
final class PlanGate
{
    public function allows(Account $account, string $feature): bool
    {
        $limits = $account->plan->limits ?? [];

        return match ($feature) {
            'create_company' => $this->underLimit($limits['max_companies'] ?? null, fn () => $account->companies()->count()),
            // Still being tried out: the platform admin turns it on per subscriber (module 24).
            'tally_sync' => (bool) $account->tally_sync,
            default => in_array('*', $limits['features'] ?? ['*'], true) || in_array($feature, $limits['features'] ?? [], true),
        };
    }

    private function underLimit(?int $max, callable $current): bool
    {
        return $max === null || $current() < $max;
    }
}
