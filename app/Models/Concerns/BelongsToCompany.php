<?php

declare(strict_types=1);

namespace App\Models\Concerns;

use App\Models\Company;
use App\Support\Tenancy\CurrentCompany;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Tenant isolation (SECURITY §1): scopes every query to the current company and
 * stamps company_id on create. company_id is never taken from user input.
 */
trait BelongsToCompany
{
    public static function bootBelongsToCompany(): void
    {
        static::addGlobalScope('company', function (Builder $builder): void {
            $companyId = app(CurrentCompany::class)->id();
            if ($companyId !== null) {
                $builder->where($builder->getModel()->getTable().'.company_id', $companyId);
            }
        });

        static::creating(function ($model): void {
            $companyId = app(CurrentCompany::class)->id();
            if ($companyId !== null) {
                $model->company_id = $companyId;
            }
            if ($model->company_id === null) {
                throw new \LogicException('Cannot create '.static::class.' without a company.');
            }
        });
    }

    /** @return BelongsTo<Company, $this> */
    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }
}
