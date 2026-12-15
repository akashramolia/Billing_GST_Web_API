<?php

declare(strict_types=1);

namespace App\Domain\Accounting;

use App\Domain\Exceptions\DomainException;
use App\Enums\VoucherType;
use App\Models\FinancialYear;
use App\Models\VoucherSeries;

/**
 * Allocates voucher numbers under a row lock (RULES B5). Must be called inside the
 * voucher's DB transaction so a failed save rolls the number back.
 */
final class VoucherNumberService
{
    /** @return array{0: VoucherSeries, 1: int, 2: string} series, sequence, formatted number */
    public function next(FinancialYear $fy, VoucherType $type, ?int $seriesId = null): array
    {
        $query = VoucherSeries::query()
            ->where('financial_year_id', $fy->id)
            ->where('voucher_type', $type->value);

        $series = $seriesId !== null
            ? (clone $query)->whereKey($seriesId)->lockForUpdate()->first()
            : (clone $query)->orderByDesc('is_default')->orderBy('id')->lockForUpdate()->first();

        if ($series === null) {
            throw new DomainException("No {$type->label()} numbering series for {$fy->label}.", 'SERIES_NOT_FOUND');
        }

        $seq = $series->next_number;
        $series->next_number = $seq + 1;
        $series->save();

        return [$series, $seq, $series->format($seq)];
    }
}
