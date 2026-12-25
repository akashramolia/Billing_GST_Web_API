<?php

declare(strict_types=1);

namespace App\Actions\Masters;

use App\Domain\Exceptions\DomainException;
use App\Models\Salesman;

/** Salesman master (T-239), used by web and API alike. */
final class SalesmanActions
{
    /** @param array{name?: string|null, mobile?: string|null, is_active?: bool|null} $data */
    public function save(array $data, ?Salesman $salesman = null): Salesman
    {
        $salesman ??= new Salesman;
        $salesman->fill([...$data, 'name' => trim((string) ($data['name'] ?? $salesman->name))]);
        if (Salesman::query()->where('name', $salesman->name)->when($salesman->exists, fn ($q) => $q->whereKeyNot($salesman->id))->exists()) {
            $message = "Salesman {$salesman->name} already exists.";
            throw new DomainException($message, 'VALIDATION_FAILED', ['name' => [$message]]);
        }
        $salesman->save();

        return $salesman;
    }

    public function delete(Salesman $salesman): void
    {
        if ($salesman->vouchers()->exists()) {
            throw new DomainException('This salesman is on saved bills. Make them inactive instead.', 'SALESMAN_IN_USE');
        }
        $salesman->delete();
    }
}
