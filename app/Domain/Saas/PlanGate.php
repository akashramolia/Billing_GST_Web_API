<?php

declare(strict_types=1);

namespace App\Domain\Saas;

use App\Models\Account;
use App\Models\User;

/** Single place to ask "does this account's plan allow X?" (ARCHITECTURE §5, module 32). */
final class PlanGate
{
    /** @param string $feature a key of Features::ALL, "create_company" or "add_user" */
    public function allows(Account $account, string $feature): bool
    {
        $plan = $account->plan;

        return match ($feature) {
            'create_company' => $this->underLimit($plan?->limit('max_companies'), fn (): int => $account->companies()->count()),
            'add_user' => $this->underLimit($plan?->limit('max_users'), fn (): int => $account->users()->count()),
            // Still being tried out: besides the plan, the platform admin turns it on per subscriber (module 24).
            'tally_sync' => $account->tally_sync && ($plan === null || $plan->includes($feature)),
            default => $plan === null || $plan->includes($feature),
        };
    }

    /** May this group admin have one more subscriber? */
    public function allowsSubscriber(User $groupAdmin): bool
    {
        return $this->underLimit($groupAdmin->adminPlan?->limit('max_subscribers'), fn (): int => $groupAdmin->managedAccounts()->count());
    }

    /**
     * Features this account can't use.
     *
     * @return list<string>
     */
    public function unavailable(Account $account): array
    {
        return array_values(array_filter(array_keys(Features::ALL), fn (string $f): bool => ! $this->allows($account, $f)));
    }

    /**
     * What the app leaves out, so that nobody there runs into a refusal: the features, plus "create_company" and
     * "add_user" once the limit is reached, and "team" (users and roles) when the owner can't have any users.
     *
     * @return list<string>
     */
    public function hiddenInApp(Account $account): array
    {
        $hidden = $this->unavailable($account);
        if (in_array('eway_bill', $hidden, true) && in_array('e_invoice', $hidden, true)) {
            $hidden[] = 'portal_logins'; // one screen in the app for both logins
        }
        foreach (['create_company', 'add_user'] as $limited) {
            if (! $this->allows($account, $limited)) {
                $hidden[] = $limited;
            }
        }
        if (in_array('add_user', $hidden, true) && $account->users()->count() <= 1) {
            $hidden[] = 'team';
        }

        return $hidden;
    }

    private function underLimit(?int $max, callable $current): bool
    {
        return $max === null || $current() < $max;
    }
}
