<?php

declare(strict_types=1);

namespace App\Filament\Support;

use App\Models\Company;
use Filament\Facades\Filament;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/** Typed access to Filament's current tenant and page records. */
final class Records
{
    /**
     * @template T of Model
     *
     * @param  class-string<T>  $class
     * @return T
     */
    public static function as(Model|int|string|null $record, string $class): Model
    {
        if (! $record instanceof $class) {
            throw new LogicException('Expected '.$class.' record.');
        }

        return $record;
    }

    public static function company(): Company
    {
        return self::as(Filament::getTenant(), Company::class);
    }
}
