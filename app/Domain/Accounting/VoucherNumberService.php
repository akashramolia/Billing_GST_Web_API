<?php

declare(strict_types=1);

namespace App\Domain\Accounting;

use App\Domain\Exceptions\DomainException;
use App\Enums\VoucherType;
use App\Models\FinancialYear;
use App\Models\Voucher;
use App\Models\VoucherSeries;
use Spatie\Activitylog\Models\Activity;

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
        // Skip a number someone typed on another bill (T-226), so an automatic number is never a repeat.
        while (self::used($fy, $type, $series->format($seq))) {
            $seq++;
        }
        $series->next_number = $seq + 1;
        $series->save();

        return [$series, $seq, $series->format($seq)];
    }

    /** Name of the series that holds imported or typed numbers that do not fit any series. */
    public const IMPORTED_SERIES = 'Imported bills';

    /**
     * A bill number typed by the user on a new bill or in place of the one it has (T-226). On top of the
     * rules of keep(): sales bills and credit notes follow GST Rule 46 (at most 16 letters, digits, / and -),
     * and the number of a deleted voucher is not given again (RULES B5).
     *
     * @return array{0: VoucherSeries, 1: int, 2: string}
     */
    public function typed(FinancialYear $fy, VoucherType $type, string $number, ?Voucher $for = null): array
    {
        $number = trim($number);
        if ($type->isSalesSide() && $type->hasItems() && ! preg_match('#^[A-Za-z0-9/\-]{1,16}$#', $number)) {
            throw self::refused('Bill number can have at most 16 characters: letters, digits, / and - only (GST rule).', 'VALIDATION_FAILED');
        }
        $deleted = Activity::query()->where('subject_type', Voucher::class)->where('event', 'deleted')
            ->where('properties->company_id', $fy->company_id)
            ->where('properties->old->financial_year_id', $fy->id)
            ->where('properties->old->voucher_type', $type->value)
            ->where('properties->old->voucher_number', $number)->exists();
        if ($deleted) {
            throw self::refused("Number {$number} was on a deleted voucher, so it can't be used again.", 'DUPLICATE_NUMBER');
        }

        return $this->keep($fy, $type, $number, $for);
    }

    /**
     * Keeps a given bill number (sales XML import, or typed by the user). A number that fits a series
     * of this type and year ("INV/0042") takes that slot and moves the series past it, so later bills
     * never repeat it. Any other number ("SS/02") goes in the "Imported bills" series and the other
     * series are left alone. A number already used for this type in this year is refused.
     *
     * @return array{0: VoucherSeries, 1: int, 2: string}
     */
    public function keep(FinancialYear $fy, VoucherType $type, string $number, ?Voucher $for = null): array
    {
        $number = trim($number);
        if ($number === '' || mb_strlen($number) > 40) {
            throw self::refused('Bill number must be 1 to 40 characters.', 'VALIDATION_FAILED');
        }

        // Locking the series first makes two saves with the same number wait for each other.
        $all = VoucherSeries::query()->where('financial_year_id', $fy->id)->where('voucher_type', $type->value)
            ->orderByDesc('is_default')->orderBy('id')->lockForUpdate()->get();
        if (self::used($fy, $type, $number, $for)) {
            throw self::refused("Bill number {$number} is already used in {$fy->label}.", 'DUPLICATE_NUMBER');
        }
        foreach ($all as $series) {
            $seq = self::sequenceIn($series, $number);
            if ($seq === null || Voucher::query()->where('series_id', $series->id)->where('number_seq', $seq)
                ->when($for, fn ($q) => $q->whereKeyNot($for->id))->exists()) {
                continue;
            }
            if ($series->next_number <= $seq) {
                $series->next_number = $seq + 1;
                $series->save();
            }

            return [$series, $seq, $number];
        }

        $imported = $all->firstWhere('name', self::IMPORTED_SERIES)
            ?? VoucherSeries::query()->create([
                'financial_year_id' => $fy->id, 'voucher_type' => $type->value, 'name' => self::IMPORTED_SERIES,
                'prefix' => 'IMP/', 'suffix' => '', 'next_number' => 1, 'padding' => 4, 'is_default' => false,
            ]);
        $seq = $imported->next_number;
        $imported->next_number = $seq + 1;
        $imported->save();

        return [$imported, $seq, $number];
    }

    private static function refused(string $message, string $code): DomainException
    {
        return new DomainException($message, $code, ['voucher_number' => [$message]]);
    }

    /** Is this number already on another voucher of this type in this year (cancelled ones count too)? */
    public static function used(FinancialYear $fy, VoucherType $type, string $number, ?Voucher $except = null): bool
    {
        return Voucher::query()->where('financial_year_id', $fy->id)->where('voucher_type', $type->value)
            ->when($except, fn ($q) => $q->whereKeyNot($except->id))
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
