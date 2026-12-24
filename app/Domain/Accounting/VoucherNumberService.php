<?php

declare(strict_types=1);

namespace App\Domain\Accounting;

use App\Domain\Exceptions\DomainException;
use App\Enums\VoucherType;
use App\Models\FinancialYear;
use App\Models\Voucher;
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

    /** Name of the series that holds imported bills whose numbers do not fit the default series. */
    public const IMPORTED_SERIES = 'Imported bills';

    /**
     * Keeps a bill number brought in from another program (sales XML import). A number that fits the
     * default series ("INV/0042") takes that slot and moves the series past it, so later bills never
     * repeat it. Any other number ("SS/02") goes in the "Imported bills" series and the default series
     * is left alone. A number already used for this type in this year is refused.
     *
     * @return array{0: VoucherSeries, 1: int, 2: string}
     */
    public function keep(FinancialYear $fy, VoucherType $type, string $number): array
    {
        $number = trim($number);
        if ($number === '' || mb_strlen($number) > 40) {
            throw new DomainException('Bill number must be 1 to 40 characters.', 'VALIDATION_FAILED');
        }
        if (self::used($fy, $type, $number)) {
            throw new DomainException("Bill number {$number} is already used in {$fy->label}.", 'DUPLICATE_NUMBER');
        }

        $default = VoucherSeries::query()->where('financial_year_id', $fy->id)->where('voucher_type', $type->value)
            ->orderByDesc('is_default')->orderBy('id')->lockForUpdate()->first();
        $seq = $default ? self::sequenceIn($default, $number) : null;
        if ($default !== null && $seq !== null && Voucher::query()->where('series_id', $default->id)->where('number_seq', $seq)->doesntExist()) {
            if ($default->next_number <= $seq) {
                $default->next_number = $seq + 1;
                $default->save();
            }

            return [$default, $seq, $number];
        }

        $imported = VoucherSeries::query()->where('financial_year_id', $fy->id)->where('voucher_type', $type->value)
            ->where('name', self::IMPORTED_SERIES)->lockForUpdate()->first()
            ?? VoucherSeries::query()->create([
                'financial_year_id' => $fy->id, 'voucher_type' => $type->value, 'name' => self::IMPORTED_SERIES,
                'prefix' => 'IMP/', 'suffix' => '', 'next_number' => 1, 'padding' => 4, 'is_default' => false,
            ]);
        $seq = $imported->next_number;
        $imported->next_number = $seq + 1;
        $imported->save();

        return [$imported, $seq, $number];
    }

    /** Is this number already on a voucher of this type in this year (cancelled ones count too)? */
    public static function used(FinancialYear $fy, VoucherType $type, string $number): bool
    {
        return Voucher::query()->where('financial_year_id', $fy->id)->where('voucher_type', $type->value)
            ->where('voucher_number', trim($number))->exists();
    }

    /** The running number if $number is exactly how $series writes it, else null. */
    private static function sequenceIn(VoucherSeries $series, string $number): ?int
    {
        $pattern = '/^'.preg_quote((string) $series->prefix, '/').'(\d{1,9})'.preg_quote((string) $series->suffix, '/').'$/';
        if (! preg_match($pattern, $number, $m)) {
            return null;
        }
        $seq = (int) $m[1];

        return $seq > 0 && $series->format($seq) === $number ? $seq : null;
    }
}
