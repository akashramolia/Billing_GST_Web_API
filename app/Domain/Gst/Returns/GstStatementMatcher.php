<?php

declare(strict_types=1);

namespace App\Domain\Gst\Returns;

use App\Enums\VoucherStatus;
use App\Enums\VoucherType;
use App\Models\GstStatement;
use App\Models\GstStatementLine;
use App\Models\Ledger;
use App\Models\Voucher;
use App\Support\Money;
use Brick\Math\BigDecimal;
use Illuminate\Support\Collection;

/**
 * Compares a month of GSTR-2A / 2B with the purchases, GST expenses, fixed assets and debit notes in the books
 * (module 27). A bill is found by supplier GSTIN and bill number; when no number fits, by GSTIN and the same amounts.
 */
final class GstStatementMatcher
{
    public const MATCHED = 'Matched';

    public const DIFFERS = 'Amount differs';

    public const ONLY_PORTAL = 'Not in books';

    public const ONLY_BOOKS = 'Not on portal';

    /** Rounding between two billing programs. */
    private const TOLERANCE = '1';

    /** @return list<array<string, mixed>> */
    public function compare(string $kind, string $month): array
    {
        $period = ReturnPeriod::make($month);
        // Months around the chosen one are matched too, so a bill the supplier filed late is not called missing.
        $months = array_map(fn (int $i): string => $period->from->addMonthsNoOverflow($i)->format('Y-m'), range(-12, 12));
        $statements = GstStatement::query()->with('lines')->where('kind', $kind)->whereIn('month', $months)->orderBy('month')->get();
        $lines = $statements->flatMap(fn (GstStatement $s) => $s->lines->each(fn (GstStatementLine $l) => $l->setAttribute('month', $s->month)));
        $books = Voucher::query()->with('party')->where('status', VoucherStatus::Posted->value)
            ->whereIn('voucher_type', [...VoucherType::inputTaxValues(), VoucherType::DebitNote->value])
            ->whereBetween('date', [$period->from->subMonthsNoOverflow(18)->toDateString(), $period->to->addMonthsNoOverflow(12)->toDateString()])
            ->orderBy('date')->orderBy('id')->get()
            ->filter(fn (Voucher $v): bool => Gstr1::gstin($v) !== null && ! self::tax($v)->isZero());

        [$found, $loose] = $this->pair($lines, $books);
        $rows = [];
        foreach ($lines->where('month', $month) as $l) {
            $rows[] = $this->row($l, $found[$l->id] ?? null, isset($loose[$l->id]));
        }
        $used = array_flip(array_map(fn (Voucher $v): int => $v->id, $found));
        if ($statements->contains('month', $month)) {
            foreach ($books as $v) {
                if (! isset($used[$v->id]) && $v->date->format('Y-m') === $month) {
                    $rows[] = $this->row(null, $v, false);
                }
            }
        }
        $order = array_flip([self::DIFFERS, self::ONLY_PORTAL, self::ONLY_BOOKS, self::MATCHED]);
        usort($rows, fn (array $a, array $b): int => [$order[$a['status']], $a['supplier'], $a['date']] <=> [$order[$b['status']], $b['supplier'], $b['date']]);

        return $rows;
    }

    /**
     * @param  Collection<int, GstStatementLine>  $lines
     * @param  Collection<int, Voucher>  $books
     * @return array{0: array<int, Voucher>, 1: array<int, true>} line id => voucher, and the lines found by amount only
     */
    private function pair(Collection $lines, Collection $books): array
    {
        $left = [];
        foreach ($books as $v) {
            $left[Gstr1::gstin($v).($v->voucher_type === VoucherType::DebitNote ? '|note' : '|bill')][$v->id] = $v;
        }
        $found = $loose = [];
        $group = fn (GstStatementLine $l): string => $l->supplier_gstin.($l->doc_type === GstStatementLine::CREDIT ? '|note' : '|bill');
        $take = function (GstStatementLine $l, \Closure $fits) use (&$left, &$found, $group): bool {
            foreach ($left[$group($l)] ?? [] as $id => $v) {
                if ($fits($v)) {
                    $found[$l->id] = $v;
                    unset($left[$group($l)][$id]);

                    return true;
                }
            }

            return false;
        };
        foreach ($lines as $l) {
            $no = self::plainNumber($l->doc_no);
            $take($l, fn (Voucher $v): bool => $v->reference_no !== null && self::plainNumber($v->reference_no) === $no && self::sameYear($l, $v));
        }
        foreach ($lines as $l) {
            if (! isset($found[$l->id]) && $take($l, fn (Voucher $v): bool => self::close($l->taxable, $v->taxable_total) && self::close(self::tax($l), self::tax($v)) && self::near($l, $v))) {
                $loose[$l->id] = true;
            }
        }

        return [$found, $loose];
    }

    /** @return array<string, mixed> */
    private function row(?GstStatementLine $l, ?Voucher $v, bool $byAmount): array
    {
        // Credit notes of a supplier lower the credit: shown as minus, like debit notes in the ITC register.
        $minus = $l !== null ? $l->doc_type === GstStatementLine::CREDIT : $v?->voucher_type === VoucherType::DebitNote;
        $signed = fn (BigDecimal|string|null $a): ?string => $a === null ? null : Money::str($minus ? Money::of((string) $a)->negated() : $a);
        $same = $l !== null && $v !== null && self::close($l->taxable, $v->taxable_total) && self::close(self::tax($l), self::tax($v));
        $portalTax = $l !== null ? self::tax($l) : null;
        $booksTax = $v !== null ? self::tax($v) : null;

        return [
            'voucher_id' => $v?->id, 'voucher_type' => $v?->voucher_type->value,
            'status' => match (true) {
                $l === null => self::ONLY_BOOKS, $v === null => self::ONLY_PORTAL, $same => self::MATCHED, default => self::DIFFERS,
            },
            'supplier' => $l->supplier_name ?? $v->party->name ?? $this->nameOf((string) $l?->supplier_gstin),
            'gstin' => $l !== null ? $l->supplier_gstin : ($v !== null ? Gstr1::gstin($v) : null),
            'bill_no' => $l !== null ? $l->doc_no : ($v?->reference_no ?: $v?->voucher_number),
            'our_no' => $v?->voucher_number,
            'found_by_amount' => $byAmount,
            'date' => $l !== null ? $l->doc_date?->toDateString() : $v?->date->toDateString(),
            'portal_taxable' => $signed($l?->taxable), 'portal_tax' => $signed($portalTax),
            'books_taxable' => $signed($v?->taxable_total), 'books_tax' => $signed($booksTax),
            'difference' => $signed(Money::of((string) ($portalTax ?? '0'))->minus((string) ($booksTax ?? '0'))),
            'itc' => $l === null ? '' : ($l->itc_available ? 'Yes' : 'No'),
        ];
    }

    private function nameOf(string $gstin): string
    {
        return (string) (Ledger::query()->where('gstin', $gstin)->value('name') ?? $gstin);
    }

    private static function tax(GstStatementLine|Voucher $d): BigDecimal
    {
        return $d instanceof Voucher ? Money::sum([$d->cgst_total, $d->sgst_total, $d->igst_total]) : Money::sum([$d->cgst, $d->sgst, $d->igst]);
    }

    private static function close(BigDecimal|string $a, BigDecimal|string $b): bool
    {
        return Money::of((string) $a)->minus((string) $b)->abs()->isLessThanOrEqualTo(self::TOLERANCE);
    }

    /** "INV/0012-A" and "inv 12a" are the same number: only letters and digits count, without leading zeros. */
    public static function plainNumber(string $no): string
    {
        $parts = preg_split('/[^A-Z0-9]+/', strtoupper($no), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        return implode('', array_map(fn (string $p): string => preg_replace('/^([A-Z]*)0+(?=\d)/', '$1', $p) ?? $p, $parts));
    }

    /** Suppliers start at 1 again every year, so the same number may exist twice. */
    private static function sameYear(GstStatementLine $l, Voucher $v): bool
    {
        return $l->doc_date === null || $l->doc_date->diffInDays($v->reference_date ?? $v->date, true) <= 300;
    }

    private static function near(GstStatementLine $l, Voucher $v): bool
    {
        return $l->doc_date === null || $l->doc_date->diffInDays($v->reference_date ?? $v->date, true) <= 45;
    }
}
