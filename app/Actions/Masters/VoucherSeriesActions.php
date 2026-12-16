<?php

declare(strict_types=1);

namespace App\Actions\Masters;

use App\Domain\Exceptions\DomainException;
use App\Models\FinancialYear;
use App\Models\Voucher;
use App\Models\VoucherSeries;
use Illuminate\Support\Facades\DB;

/**
 * Invoice & voucher numbering series (modules 03, 20). Used by the API and the web panel.
 * Numbers are unique per company + FY + type + series; a series can't go back below a number it has given.
 */
final class VoucherSeriesActions
{
    /**
     * @param  array{financial_year_id: int, voucher_type: string, name?: string|null, prefix?: string|null, suffix?: string|null, next_number?: int|null, padding?: int|null, is_default?: bool|null}  $data
     */
    public function create(array $data): VoucherSeries
    {
        FinancialYear::query()->findOrFail($data['financial_year_id']);
        $name = $this->name($data['name'] ?? null);
        $this->assertUniqueName((int) $data['financial_year_id'], (string) $data['voucher_type'], $name);

        return DB::transaction(function () use ($data, $name): VoucherSeries {
            $series = VoucherSeries::query()->create([
                'financial_year_id' => (int) $data['financial_year_id'],
                'voucher_type' => (string) $data['voucher_type'],
                'name' => $name,
                'prefix' => (string) ($data['prefix'] ?? ''),
                'suffix' => (string) ($data['suffix'] ?? ''),
                'next_number' => (int) ($data['next_number'] ?? 1),
                'padding' => (int) ($data['padding'] ?? 4),
                'is_default' => (bool) ($data['is_default'] ?? false),
            ]);
            $this->ensureSingleDefault($series);

            return $series;
        });
    }

    /**
     * Type and financial year never change; only the format and the next number do.
     *
     * @param  array{name?: string|null, prefix?: string|null, suffix?: string|null, next_number?: int|null, padding?: int|null, is_default?: bool|null}  $data
     */
    public function update(VoucherSeries $series, array $data): VoucherSeries
    {
        if (array_key_exists('name', $data)) {
            $name = $this->name($data['name']);
            $this->assertUniqueName($series->financial_year_id, $series->voucher_type->value, $name, $series->id);
            $series->name = $name;
        }
        foreach (['prefix', 'suffix'] as $field) {
            if (array_key_exists($field, $data)) {
                $series->{$field} = (string) ($data[$field] ?? '');
            }
        }
        if (isset($data['padding'])) {
            $series->padding = (int) $data['padding'];
        }
        if (isset($data['next_number'])) {
            $next = (int) $data['next_number'];
            $used = (int) Voucher::query()->where('series_id', $series->id)->max('number_seq');
            if ($next <= $used) {
                $message = "Next number must be higher than {$used}, the last number used.";
                throw new DomainException($message, 'VALIDATION_FAILED', ['next_number' => [$message]]);
            }
            $series->next_number = $next;
        }
        if (array_key_exists('is_default', $data) && $data['is_default'] !== null) {
            $series->is_default = (bool) $data['is_default'];
        }

        return DB::transaction(function () use ($series): VoucherSeries {
            $series->save();
            $this->ensureSingleDefault($series);

            return $series;
        });
    }

    private function name(?string $name): string
    {
        $name = trim((string) $name);

        return $name === '' ? 'Default' : $name;
    }

    private function assertUniqueName(int $fyId, string $type, string $name, ?int $ignoreId = null): void
    {
        $exists = VoucherSeries::query()->where('financial_year_id', $fyId)->where('voucher_type', $type)->where('name', $name)
            ->when($ignoreId !== null, fn ($q) => $q->whereKeyNot($ignoreId))->exists();
        if ($exists) {
            $message = "A series named \"{$name}\" already exists for this voucher type and year.";
            throw new DomainException($message, 'VALIDATION_FAILED', ['name' => [$message]]);
        }
    }

    private function ensureSingleDefault(VoucherSeries $series): void
    {
        if ($series->is_default) {
            VoucherSeries::query()->where('financial_year_id', $series->financial_year_id)
                ->where('voucher_type', $series->voucher_type->value)
                ->whereKeyNot($series->id)->update(['is_default' => false]);
        }
    }
}
