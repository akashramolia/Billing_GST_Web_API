<?php

declare(strict_types=1);

namespace App\Models;

use App\Support\Tenancy\CurrentCompany;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/** Units: global (company_id null) + company-specific. */
class Unit extends Model
{
    protected $fillable = ['code', 'name', 'uqc', 'decimals'];

    protected static function booted(): void
    {
        static::addGlobalScope('company', function (Builder $builder): void {
            $companyId = app(CurrentCompany::class)->id();
            if ($companyId !== null) {
                $builder->where(fn (Builder $q) => $q->whereNull('units.company_id')->orWhere('units.company_id', $companyId));
            }
        });
        static::creating(function (Unit $unit): void {
            if ($unit->company_id === null) {
                $unit->company_id = app(CurrentCompany::class)->id();
            }
        });
    }

    public function isGlobal(): bool
    {
        return $this->company_id === null;
    }
}
