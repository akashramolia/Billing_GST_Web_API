<?php

declare(strict_types=1);

namespace App\Pdf;

use App\Enums\PaymentMode;
use App\Enums\VoucherType;
use App\Exports\ReportExporter;
use App\Models\Company;
use App\Models\Ledger;
use App\Support\Money;
use Barryvdh\DomPDF\Facade\Pdf;
use Barryvdh\DomPDF\PDF as LaravelPdf;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Dompdf\FontMetrics;

/**
 * Ledger statement PDF in the two printed layouts accountants know (T-281, Akash 25 Dec):
 *  - tally   "Traditional": Date | Particulars (To/By) | Narration | Vch Type | Vch No. | Debit | Credit, with
 *            "Carried Over" / "Brought Forward" totals at each page break and the closing balance on the smaller side.
 *  - miracle "Memo style": two sides, Credit Particulars | Debit Particulars, each line "amount date type",
 *            bills with their number underneath, opening balance on top and closing balance on the smaller side.
 *
 * Pages are cut here, not by dompdf, because the page totals have to be known before drawing. Every row has a fixed
 * height and text that could wrap is cut to fit its column, so each planned page is exactly one printed page.
 * The plain "standard" layout stays with ReportExporter's generic report view.
 */
final class LedgerPdf
{
    /** code => label, for the company default and the per-print choice (web + API). */
    public const STYLES = ['standard' => 'Standard', 'tally' => 'Traditional (A4)', 'miracle' => 'Memo style (A4)'];

    /** Usable height of an A4 page in points: 842 less the @page margins (28 top, 24 bottom) and a safety gap. */
    private const PAGE = 776.0;

    // Traditional: heights in points, matched by the view's CSS.
    public const T_HEAD_FIRST = 150.0;

    public const T_HEAD_NEXT = 40.0;

    public const T_COLS = 22.0;

    public const T_ROW = 13.0;

    public const T_FORWARD = 22.0;

    public const T_CARRY = 40.0;

    public const T_END = 62.0;

    // Memo style.
    public const M_HEAD = 84.0;

    public const M_COLS = 18.0;

    public const M_ROW = 12.6;

    public const M_END = 3;

    /** The page plan of the last render, for checks. @var array<string, mixed>|null */
    public ?array $lastPlan = null;

    /** @return list<string> */
    public static function codes(): array
    {
        return array_keys(self::STYLES);
    }

    /** The layout a ledger PDF prints in: the one picked for this print, else the company default. */
    public static function styleFor(Company $company, ?string $picked): string
    {
        $style = $picked ?: (string) $company->setting('ledger_print_style');

        return isset(self::STYLES[$style]) ? $style : 'standard';
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @param  array<string, mixed>  $meta
     */
    public function render(Company $company, array $rows, array $meta, string $style): LaravelPdf
    {
        $ledger = Ledger::withTrashed()->find((int) ($meta['filters']['ledger_id'] ?? 0));
        $data = [
            'company' => $company,
            'companyLines' => self::companyLines($company),
            'ledger' => $ledger,
            'ledgerLines' => $ledger ? self::ledgerLines($ledger) : [],
            'from' => (string) ($meta['filters']['from'] ?? ''),
            'to' => (string) ($meta['filters']['to'] ?? ''),
        ];
        $view = $style === 'miracle' ? 'pdf.reports.ledger-memo' : 'pdf.reports.ledger-traditional';

        // Plan the pages, draw them and check dompdf printed exactly that many; if a page ran over, plan with less room.
        $pdf = null;
        foreach ([self::PAGE, self::PAGE - 20, self::PAGE - 50] as $room) {
            $pdf = Pdf::setPaper('a4', 'portrait');
            $plan = $style === 'miracle' ? $this->memo($rows, $room) : $this->traditional($rows, $pdf->getDomPDF()->getFontMetrics(), $room);
            $pdf->loadHTML(view($view, $data + $plan)->render());
            $pdf->render();
            $this->lastPlan = $plan;
            if ($pdf->getDomPDF()->getCanvas()->get_page_count() === count($plan['pages'])) {
                break;
            }
        }

        return $pdf;
    }

    /**
     * Traditional pages: rows with To/By, date shown when it changes, page totals carried over.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return array{pages: list<array{rows: list<array<string, mixed>>, forward: ?array{0: string, 1: string}, carry: ?array{0: string, 1: string}}>, end: array<string, mixed>}
     */
    public function traditional(array $rows, ?FontMetrics $metrics = null, float $room = self::PAGE): array
    {
        $lines = [];
        $dr = Money::zero();
        $cr = Money::zero();
        $lastDate = null;
        foreach ($rows as $i => $r) {
            $d = Money::of($r['debit'] ?? '0');
            $c = Money::of($r['credit'] ?? '0');
            $opening = $i === 0 && ($r['particulars'] ?? null) === 'Opening Balance' && empty($r['voucher_id']);
            if ($opening && $d->isZero() && $c->isZero()) {
                continue;
            }
            $dr = $dr->plus($d);
            $cr = $cr->plus($c);
            $date = (string) $r['date'];
            $lines[] = [
                'date' => $date === $lastDate ? '' : CarbonImmutable::parse($date)->format('j-M-y'),
                'side' => $d->isPositive() || ($d->isZero() && $c->isZero()) ? 'To' : 'By',
                'account' => self::fit($metrics, $opening ? 'Opening Balance' : (string) ($r['main_account'] ?? $r['particulars'] ?? ''), true, 8.6, 98),
                'narration' => self::fit($metrics, trim((string) preg_replace('/\s+/', ' ', (string) ($r['narration'] ?? ''))), false, 5.6, 122),
                'type' => self::fit($metrics, (string) ($r['voucher_type'] ?? ''), true, 6.6, 45),
                'number' => self::fit($metrics, (string) ($r['voucher_number'] ?? ''), false, 8, 70),
                'debit' => $d->isZero() ? '' : Money::format($d),
                'credit' => $c->isZero() ? '' : Money::format($c),
                'd' => $d, 'c' => $c,
            ];
            $lastDate = $date;
        }

        // Cut pages: rows that fit after the page's header, keeping room for "Carried Over", or for the closing block on the last.
        $pages = [];
        $n = count($lines);
        $i = 0;
        $runDr = Money::zero();
        $runCr = Money::zero();
        do {
            $first = $pages === [];
            $top = ($first ? self::T_HEAD_FIRST : self::T_HEAD_NEXT + self::T_FORWARD) + self::T_COLS;
            $fitLast = (int) floor(($room - $top - self::T_END) / self::T_ROW);
            $fitMore = (int) floor(($room - $top - self::T_CARRY) / self::T_ROW);
            $left = $n - $i;
            $last = $left <= $fitLast;
            $take = $last ? $left : max(0, min($fitMore, $left - 1));
            $forward = $first ? null : [Money::format($runDr), Money::format($runCr)];
            $slice = array_slice($lines, $i, $take);
            foreach ($slice as $l) {
                $runDr = $runDr->plus($l['d']);
                $runCr = $runCr->plus($l['c']);
            }
            $i += $take;
            $pages[] = ['rows' => $slice, 'forward' => $forward, 'carry' => $last ? null : [Money::format($runDr), Money::format($runCr)]];
        } while (! $last);

        $diff = $dr->minus($cr);
        $total = $diff->isNegative() ? $cr : $dr;

        return ['pages' => $pages, 'end' => [
            'debit' => Money::format($dr), 'credit' => Money::format($cr),
            'closing' => $diff->isZero() ? null : Money::format($diff->abs()),
            // A debit balance closes on the credit side ("By"), a credit balance on the debit side ("To").
            'closing_side' => $diff->isNegative() ? 'To' : 'By',
            'total' => Money::format($total),
        ]];
    }

    /**
     * Memo-style pages: the credit side on the left, the debit side on the right, paired line by line.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return array{pages: list<list<array{0: ?array<string, mixed>, 1: ?array<string, mixed>}>>, end: list<array{0: ?array<string, mixed>, 1: ?array<string, mixed>}>}
     */
    public function memo(array $rows, float $room = self::PAGE): array
    {
        $credit = [];
        $debit = [];
        $dr = Money::zero();
        $cr = Money::zero();
        foreach ($rows as $i => $r) {
            $d = Money::of($r['debit'] ?? '0');
            $c = Money::of($r['credit'] ?? '0');
            if ($i === 0 && ($r['particulars'] ?? null) === 'Opening Balance' && empty($r['voucher_id'])) {
                if ($d->isPositive()) {
                    $debit[] = ['amount' => self::plain($d), 'text' => 'DB Opening Balance', 'bold' => true];
                } elseif ($c->isPositive()) {
                    $credit[] = ['amount' => self::plain($c), 'text' => 'CR Opening Balance', 'bold' => true];
                }
                $dr = $dr->plus($d);
                $cr = $cr->plus($c);

                continue;
            }
            $dr = $dr->plus($d);
            $cr = $cr->plus($c);
            $kind = VoucherType::tryFrom((string) ($r['voucher_kind'] ?? ''));
            $lines = [['amount' => self::plain($d->isPositive() ? $d : $c), 'date' => CarbonImmutable::parse((string) $r['date'])->format('d/m/Y'), 'text' => self::short($kind, $r['payment_mode'] ?? null, (string) ($r['voucher_type'] ?? ''))]];
            if ($kind !== null && $kind->hasItems()) {
                $no = $kind === VoucherType::Purchase || $kind === VoucherType::DebitNote ? ($r['reference'] ?: $r['voucher_number']) : $r['voucher_number'];
                $lines[] = ['bill' => (string) $no];
            }
            if ($d->isPositive()) {
                array_push($debit, ...$lines);
            } else {
                array_push($credit, ...$lines);
            }
        }

        $pairs = [];
        for ($i = 0, $n = max(count($credit), count($debit)); $i < $n; $i++) {
            $pairs[] = [$credit[$i] ?? null, $debit[$i] ?? null];
        }

        // Closing block: the smaller side's subtotal, the closing balance under it, then both totals.
        $diff = $dr->minus($cr);
        $total = ['amount' => self::plain($diff->isNegative() ? $cr : $dr), 'total' => true];
        $end = [];
        if (! $diff->isZero()) {
            $onLeft = $diff->isPositive();
            $sub = ['amount' => self::plain($onLeft ? $cr : $dr), 'subtotal' => true];
            $close = ['amount' => self::plain($diff->abs()), 'text' => ($onLeft ? 'DB' : 'CR').' Closing Balance', 'bold' => true];
            $end[] = $onLeft ? [$sub, null] : [null, $sub];
            $end[] = $onLeft ? [$close, null] : [null, $close];
        }
        $end[] = [$total, $total];

        $per = (int) floor(($room - self::M_HEAD - self::M_COLS) / self::M_ROW);
        $pages = array_chunk($pairs, $per);
        if ($pages === []) {
            $pages = [[]];
        }
        // The closing block stays with the last lines; when it doesn't fit, it starts the next page.
        if (count($pages[count($pages) - 1]) + count($end) > $per) {
            $pages[] = [];
        }

        return ['pages' => $pages, 'end' => $end];
    }

    /** Miracle's voucher short names: Sale, Purc, BRct, CRct, BPmt, CPmt, Jrnl, CrNt, DrNt. */
    public static function short(?VoucherType $type, mixed $mode, string $label): string
    {
        $cash = ($mode instanceof PaymentMode ? $mode->value : $mode) === 'cash';

        return match ($type) {
            VoucherType::Sales => 'Sale',
            VoucherType::Purchase => 'Purc',
            VoucherType::Receipt => $cash ? 'CRct' : 'BRct',
            VoucherType::Payment => $cash ? 'CPmt' : 'BPmt',
            VoucherType::Journal => 'Jrnl',
            VoucherType::CreditNote => 'CrNt',
            VoucherType::DebitNote => 'DrNt',
            default => mb_substr($label, 0, 4),
        };
    }

    /** Amount the way Miracle prints it: two decimals, no grouping. */
    public static function plain(BigDecimal $v): string
    {
        return (string) $v->toScale(2, RoundingMode::HalfUp);
    }

    /** @return list<string> */
    public static function companyLines(Company $company): array
    {
        $lines = array_values(array_filter(array_map(fn ($l) => trim((string) $l), preg_split('/\r\n|\r|\n/', (string) $company->address) ?: [])));
        $place = trim(implode(' ', array_filter([$company->city ? strtoupper((string) $company->city) : null, $company->pincode])));
        if ($place !== '' && ! str_contains(strtoupper(implode(' ', $lines)), strtoupper((string) $company->city))) {
            $lines[] = $place;
        }
        if ($lines === []) {
            $address = ReportExporter::address($company);
            $lines = $address === '' ? [] : [$address];
        }

        return array_slice($lines, 0, 3);
    }

    /** @return list<string> */
    public static function ledgerLines(Ledger $ledger): array
    {
        $lines = array_values(array_filter(array_map(fn ($l) => trim((string) $l), preg_split('/\r\n|\r|\n/', (string) $ledger->address) ?: [])));
        $place = trim(implode(' - ', array_filter([$ledger->city, $ledger->pincode])));
        if ($place !== '') {
            $lines[] = $place;
        }

        return array_slice($lines, 0, 2);
    }

    /** Cut text so it stays on one line in a column of $width points. */
    public static function fit(?FontMetrics $metrics, string $text, bool $bold, float $size, float $width): string
    {
        if ($text === '' || $metrics === null) {
            return $text;
        }
        $font = $metrics->getFont('Helvetica', $bold ? 'bold' : 'normal');
        if ($font === null || $metrics->getTextWidth($text, $font, $size) <= $width) {
            return $text;
        }
        while (mb_strlen($text) > 1 && $metrics->getTextWidth($text.'…', $font, $size) > $width) {
            $text = mb_substr($text, 0, -1);
        }

        return rtrim($text).'…';
    }
}
