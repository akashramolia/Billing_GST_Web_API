<?php

declare(strict_types=1);

namespace App\Domain\Gst\Returns;

use App\Domain\Exceptions\DomainException;
use Carbon\CarbonImmutable;

/**
 * Month(s) a GST return covers. month is "2026-12"; type:
 * monthly = that month, iff = that month (B2B bills and notes only), quarterly = the quarter the month is in,
 * quarterly_iff = the quarter, but B2B bills and notes only of its last month because the IFF had the first two.
 */
final readonly class ReturnPeriod
{
    public const TYPES = ['monthly', 'iff', 'quarterly', 'quarterly_iff'];

    private function __construct(public string $type, public CarbonImmutable $from, public CarbonImmutable $to) {}

    public static function make(?string $month, ?string $type = 'monthly'): self
    {
        $type = in_array($type, self::TYPES, true) ? $type : 'monthly';
        $start = preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', (string) $month) === 1
            ? CarbonImmutable::parse($month.'-01')
            : CarbonImmutable::today()->startOfMonth()->subMonthNoOverflow(); // a return is filed for the month that ended
        if (str_starts_with($type, 'quarterly')) {
            return new self($type, $start->startOfQuarter(), $start->endOfQuarter());
        }
        if ($type === 'iff' && $start->month % 3 === 0) {
            throw new DomainException('IFF is only for the first two months of a quarter. The last month goes into the quarterly GSTR-1.', 'IFF_LAST_MONTH');
        }

        return new self($type, $start, $start->endOfMonth());
    }

    /** First day from which B2B bills and notes are reported. */
    public function b2bFrom(): CarbonImmutable
    {
        return $this->type === 'quarterly_iff' ? $this->to->startOfMonth() : $this->from;
    }

    /** "2026-12": the last month of the period. */
    public function month(): string
    {
        return $this->to->format('Y-m');
    }

    /** "122026", the portal's return period. */
    public function portal(): string
    {
        return $this->to->format('mY');
    }

    public function label(): string
    {
        return $this->from->month === $this->to->month ? $this->from->format('F Y') : $this->from->format('M').' to '.$this->to->format('M Y');
    }

    /** Last 24 months for a picker, newest first. @return array<string, string> "2026-12" => "December 2026" */
    public static function months(): array
    {
        $out = [];
        for ($i = 0, $m = CarbonImmutable::today()->startOfMonth(); $i < 24; $i++, $m = $m->subMonthNoOverflow()) {
            $out[$m->format('Y-m')] = $m->format('F Y');
        }

        return $out;
    }
}
