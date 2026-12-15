<?php

declare(strict_types=1);

namespace App\Support\Tenancy;

use App\Models\Company;

/**
 * Holds the company the current request works in. Set by EnsureCompanyAccess (API)
 * and by Filament tenancy (web). Bound as a scoped singleton.
 */
final class CurrentCompany
{
    private ?Company $company = null;

    public function set(?Company $company): void
    {
        $this->company = $company;
    }

    public function get(): ?Company
    {
        return $this->company;
    }

    public function id(): ?int
    {
        return $this->company?->id;
    }

    public function require(): Company
    {
        if ($this->company === null) {
            throw new \LogicException('No current company set.');
        }

        return $this->company;
    }

    /**
     * Run a callback with a given company as current (jobs, seeders, tests).
     *
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    public function runAs(Company $company, callable $callback): mixed
    {
        $previous = $this->company;
        $this->company = $company;
        try {
            return $callback();
        } finally {
            $this->company = $previous;
        }
    }
}
