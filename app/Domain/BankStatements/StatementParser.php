<?php

declare(strict_types=1);

namespace App\Domain\BankStatements;

use App\Domain\Exceptions\DomainException;
use App\Support\Money;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;

/**
 * Finds the transactions in a bank statement of any bank (module 25). It looks for the heading row (Date, Particulars,
 * Withdrawal, Deposit, Balance under any of their names), places every figure under the nearest heading and then
 * proves each line with the running balance, which also settles whether money came in or went out.
 *
 * @phpstan-import-type Word from StatementPdf
 * @phpstan-import-type Row from StatementPdf
 *
 * @phpstan-type Column array{x: float, r: float}
 * @phpstan-type Line array{date: string, narration: string, reference: ?string, withdrawal: string, deposit: string, balance: ?string, balance_ok: ?bool}
 * @phpstan-type Draft array{date: ?string, day: ?string, text: list<array{y: float, t: string}>, ref: string, debit: ?BigDecimal, credit: ?BigDecimal, amount: ?BigDecimal, sign: ?int, balance: ?BigDecimal, y: float, page: int}
 */
final class StatementParser
{
    private const HEADINGS = [
        'withdraw' => 'debit', 'debit' => 'debit', 'paidout' => 'debit', 'deposit' => 'credit', 'credit' => 'credit', 'paidin' => 'credit',
        'balance' => 'balance', 'amount' => 'amount', 'amt' => 'amount',
        'particular' => 'text', 'narration' => 'text', 'description' => 'text', 'remark' => 'text', 'detail' => 'text',
        'chq' => 'ref', 'cheque' => 'ref', 'reference' => 'ref', 'refno' => 'ref', 'utr' => 'ref', 'instrument' => 'ref',
        'date' => 'date',
    ];

    private const MONEY = '/^[₹+\-(]*(?:rs\.?|inr)?(\d{1,3}(?:,\d{2,3})+|\d+)(\.\d{1,2})?\)?-?\(?(cr|dr|c|d)?\.?\)?$/iu';

    private const MONTHS = 'jan|feb|mar|apr|may|jun|jul|aug|sep|oct|nov|dec';

    /** @var array<string, Column> */
    private array $columns = [];

    /** @var list<Draft> */
    private array $drafts = [];

    private ?BigDecimal $opening = null;

    /** @return array{lines: list<Line>, opening: ?string, closing: ?string, from: string, to: string, unproved: int} */
    public function parse(StatementPdf $pdf): array
    {
        if (! $pdf->hasText()) {
            throw new DomainException('This PDF is a scanned picture, so its entries cannot be read. Download the statement as a PDF from net banking or the bank\'s app.', 'STATEMENT_SCANNED');
        }
        $this->columns = [];
        $this->drafts = [];
        $this->opening = null;
        $orphans = [];
        foreach ($pdf->pages as $n => $rows) {
            array_push($orphans, ...$this->readPage($n, $rows));
        }
        $this->attach($orphans);
        $this->fillDates();
        $lines = $this->prove();
        if ($lines === []) {
            throw new DomainException('No bank entries were found in this PDF. Check that it is an account statement with date, withdrawal, deposit and balance columns.', 'STATEMENT_EMPTY');
        }
        $dates = array_column($lines, 'date');

        return [
            'lines' => $lines,
            'opening' => $this->opening !== null ? Money::str($this->opening) : null,
            'closing' => $lines[count($lines) - 1]['balance'],
            'from' => min($dates), 'to' => max($dates),
            'unproved' => count(array_filter($lines, fn (array $l): bool => $l['balance_ok'] === false)),
        ];
    }

    /**
     * @param  list<Row>  $rows
     * @return list<array{y: float, h: float, page: int, t: string, ref: string}> text rows that hold no entry of their own
     */
    private function readPage(int $page, array $rows): array
    {
        $headings = [];
        for ($i = 0; $i < count($rows); $i++) {
            $found = $this->heading($rows, $i);
            if ($found !== null) {
                $headings[$i] = $found;
                $i = $found[1]; // the rest of a heading of two or three rows is not another heading
            }
        }
        // Address lines above the heading are not entries. A page without a heading goes on with the last page's columns.
        $on = $headings === [] && $this->columns !== [];
        $orphans = [];
        $skip = -1;
        $previousY = null;
        $previousH = 0.0;
        foreach ($rows as $i => $row) {
            if (isset($headings[$i])) {
                [$this->columns, $skip] = $headings[$i];
                $on = true;
                $previousY = null;
            }
            if (! $on || $i <= $skip) {
                continue;
            }
            $text = StatementPdf::text($row);
            $cells = $this->cells($row);
            $hasMoney = $cells['debit'] ?? $cells['credit'] ?? $cells['amount'] ?? null;
            $isTotal = preg_match('/\b(total|closing balance|statement summary)\b|carried forward|\bc\/f\b/i', $text) === 1;
            if ($cells['date'] === null && $cells['day'] === null && ($hasMoney === null || $cells['balance'] === null || $isTotal)) {
                if ($cells['year'] !== null && $this->drafts !== [] && end($this->drafts)['date'] === null) {
                    $last = array_key_last($this->drafts);
                    $this->drafts[$last]['date'] = self::date($this->drafts[$last]['day'].' '.$cells['year']);
                }
                $far = $previousY !== null && $previousY - $row['y'] > 3.2 * max($row['h'], $previousH);
                if ($isTotal || $far || preg_match('/opening balance|computer.generated|registered office|\bpage\s*(no\.?)?\s*:?\s*\d+|^\W*end of statement|legends?\b|^\*+/i', $text) === 1) {
                    if (preg_match('/opening balance|brought forward|\bb\/f\b/i', $text) === 1 && $cells['balance'] !== null && $this->drafts === []) {
                        $this->opening = $cells['balance'];
                        $previousY = null;

                        continue;
                    }
                    $on = false; // the table has ended; a dated row below starts it again
                    foreach (array_slice($rows, $i + 1) as $later) {
                        $next = $this->cells($later);
                        if ($next['date'] !== null && ($next['balance'] !== null || ($next['debit'] ?? $next['credit'] ?? $next['amount']) !== null)) {
                            $on = true;
                            break;
                        }
                    }

                    continue;
                }
                if ($cells['text'] !== '' || $cells['ref'] !== '') {
                    $orphans[] = ['y' => $row['y'], 'h' => $row['h'], 'page' => $page, 't' => $cells['text'], 'ref' => $cells['ref']];
                    $previousY = $row['y'];
                    $previousH = $row['h'];
                }

                continue;
            }
            $previousY = $row['y'];
            $previousH = $row['h'];
            if ($hasMoney === null || ($hasMoney->isZero() && ($cells['credit'] ?? $hasMoney)->isZero())) {
                if ($cells['balance'] !== null && $this->drafts === []) {
                    $this->opening = $cells['balance']; // "01/04/2026 B/F 5,000.00"
                }

                continue;
            }
            if ($isTotal) {
                continue;
            }
            $this->drafts[] = [
                'date' => $cells['date'], 'day' => $cells['day'],
                'text' => $cells['text'] === '' ? [] : [['y' => $row['y'], 't' => $cells['text']]], 'ref' => $cells['ref'],
                'debit' => $cells['debit'], 'credit' => $cells['credit'], 'amount' => $cells['amount'], 'sign' => $cells['sign'], 'balance' => $cells['balance'],
                'y' => $row['y'], 'page' => $page,
            ];
        }

        return $orphans;
    }

    /**
     * Columns of a heading that starts on row $i (it can run over three rows) and its last row, or null.
     *
     * @param  list<Row>  $rows
     * @return array{0: array<string, Column>, 1: int}|null
     */
    private function heading(array $rows, int $i): ?array
    {
        $best = null;
        $words = [];
        for ($n = $i; $n < min($i + 3, count($rows)); $n++) {
            if ($n > $i && $rows[$n - 1]['y'] - $rows[$n]['y'] > 2.4 * max($rows[$n]['h'], $rows[$n - 1]['h'])) {
                break;
            }
            $text = StatementPdf::text($rows[$n]);
            if (self::startDate($text) !== null || preg_match('/\d[\d,]*\.\d{2}\b/', $text) === 1) {
                break; // already an entry
            }
            array_push($words, ...$rows[$n]['words']);
            $columns = self::columnsFrom($words);
            if ($columns !== null && ($best === null || count($columns) >= count($best[0]))) {
                $best = [$columns, $n];
            }
        }
        // The first row must belong to the heading, or a line of text above it would be taken along.
        if ($best === null || ($best[1] > $i && self::kinds($rows[$i]['words']) < 2)) {
            return null;
        }

        return $best;
    }

    /** @param list<Word> $words */
    private static function kinds(array $words): int
    {
        return count(array_unique(array_filter(array_map(fn (array $w): ?string => self::kind($w['t']), $words))));
    }

    private static function kind(string $word): ?string
    {
        $w = strtolower((string) preg_replace('/[^a-z\/]/i', '', $word));
        if (preg_match('#^(dr|debit|d)/(cr|credit|c)$|^(cr|credit|c)/(dr|debit|d)$#', $w) === 1) {
            return 'type';
        }
        if ($w === 'ref') {
            return 'ref';
        }
        if ($w === 'dr' || $w === 'cr') {
            return $w === 'dr' ? 'debit' : 'credit';
        }
        foreach (self::HEADINGS as $needle => $kind) {
            if (str_contains(str_replace('/', '', $w), $needle)) {
                return $kind;
            }
        }

        return null;
    }

    /**
     * @param  list<Word>  $words
     * @return array<string, Column>|null
     */
    private static function columnsFrom(array $words): ?array
    {
        $spots = [];
        foreach ($words as $n => $w) {
            $kind = self::kind($w['t']);
            if ($kind !== null) {
                $before = $words[$n - 1] ?? null;
                // "Transaction Remarks": the column starts at the first word.
                $joined = $kind === 'text' && $before !== null && self::kind($before['t']) === null && $w['x'] > $before['r'] && $w['x'] - $before['r'] < 5;
                $spots[$kind][] = ['x' => $joined ? $before['x'] : $w['x'], 'r' => $w['r']];
            }
        }
        // "Withdrawal Amount": the word Amount belongs to that column, it is not a column of its own.
        if (isset($spots['debit'], $spots['credit'])) {
            $near = min(array_map(fn (array $d): float => min(array_map(fn (array $c): float => max($c['x'] - $d['r'], $d['x'] - $c['r']), $spots['credit'])), $spots['debit']));
            if ($near < 4 && count($words) > 0 && self::sameSpot($spots['debit'], $spots['credit'])) {
                // "Withdrawal (Dr) / Deposit (Cr)" over one column of figures.
                $spots['amount'] = [...$spots['debit'], ...$spots['credit']];
                unset($spots['debit'], $spots['credit']);
            } else {
                unset($spots['amount']);
            }
        } elseif (isset($spots['amount'])) {
            unset($spots['debit'], $spots['credit']);
        }
        if (! isset($spots['date']) || ! (isset($spots['debit'], $spots['credit']) || isset($spots['amount']))
            || ! (isset($spots['balance']) || isset($spots['text']))) {
            return null;
        }
        $columns = [];
        foreach ($spots as $kind => $list) {
            if (in_array($kind, ['date', 'text', 'ref'], true)) {
                usort($list, fn (array $a, array $b): int => $a['x'] <=> $b['x']);
                $columns[$kind] = $kind === 'date' ? ['x' => $list[0]['x'], 'r' => $list[count($list) - 1]['r']] : $list[0];
            } else {
                $columns[$kind] = ['x' => min(array_column($list, 'x')), 'r' => max(array_column($list, 'r'))];
            }
        }

        return $columns;
    }

    /** @param list<Column> $a @param list<Column> $b */
    private static function sameSpot(array $a, array $b): bool
    {
        $ax = min(array_column($a, 'x'));
        $ar = max(array_column($a, 'r'));
        $bx = min(array_column($b, 'x'));
        $br = max(array_column($b, 'r'));

        return min($ar, $br) - max($ax, $bx) > 0.5 * min($ar - $ax, $br - $bx);
    }

    /**
     * Puts each word of a row in its column.
     *
     * @param  Row  $row
     * @return array{date: ?string, day: ?string, year: ?string, text: string, ref: string, debit: ?BigDecimal, credit: ?BigDecimal, amount: ?BigDecimal, sign: ?int, balance: ?BigDecimal}
     */
    private function cells(array $row): array
    {
        $out = ['date' => null, 'day' => null, 'year' => null, 'text' => '', 'ref' => '', 'debit' => null, 'credit' => null, 'amount' => null, 'sign' => null, 'balance' => null];
        $words = $row['words'];
        $textLeft = $this->columns['text']['x'] ?? $this->columns['date']['r'];
        [$out['date'], $out['day'], $used] = self::startDate(StatementPdf::text($row)) ?? [null, null, 0];
        $dateEdge = max($this->columns['date']['r'], $this->columns['date']['x'] + 40);
        if ($used > 0 && ($words[0]['x'] > $dateEdge + 10 || $words[0]['x'] < $this->columns['date']['x'] - 60)) {
            [$out['date'], $out['day'], $used] = [null, null, 0]; // a date inside the narration
        }
        if ($used === 0 && preg_match('/^(19|20)\d{2}$/', $words[0]['t']) === 1 && $words[0]['x'] <= $dateEdge) {
            $out['year'] = $words[0]['t'];
        }
        $moneyFrom = min(array_map(fn (string $k): float => $this->columns[$k]['x'] ?? INF, ['debit', 'credit', 'amount', 'balance']));
        $taken = [];
        $last = null;
        foreach ($words as $i => $w) {
            if ($i < $used) {
                continue;
            }
            $t = $w['t'];
            if ($last !== null && preg_match('/^\(?(cr|dr|c|d)\.?\)?$/i', $t, $m) === 1 && $w['x'] > $moneyFrom) {
                $this->sign($out, $last, strtolower($m[1][0]) === 'c' ? 1 : -1);

                continue;
            }
            if (preg_match(self::MONEY, $t, $m) === 1 && $w['x'] > $textLeft) {
                $kind = $this->moneyColumn($w, isset($m[2]) && $m[2] !== '');
                if ($kind !== null && ! isset($taken[$kind])) {
                    $taken[$kind] = true;
                    $out[$kind] = BigDecimal::of(str_replace(',', '', $m[1]).($m[2] ?? ''));
                    $last = $kind;
                    $negative = preg_match('/^[₹(]*-|-$/u', $t) === 1 || (str_starts_with($t, '(') && str_ends_with($t, ')') && empty($m[3]));
                    if (! empty($m[3]) || $negative) {
                        $this->sign($out, $kind, ! $negative && strtolower($m[3][0] ?? 'c') === 'c' ? 1 : -1);
                    }

                    continue;
                }
            }
            if ($t === '-' || ($w['r'] <= $textLeft + 1 && (preg_match('/^[\d:.\/-]+$|^(am|pm)$/i', $t) === 1 || preg_match('/^\d{0,2}[ \/-]?('.self::MONTHS.')[a-z]*[\/-]?\d{0,4}$/i', $t) === 1))) {
                continue; // serial number, time or value date before the narration
            }
            $ref = $this->columns['ref'] ?? null;
            if ($ref !== null && ($ref['x'] > $textLeft ? $w['x'] >= $ref['x'] - 6 : $w['x'] < min($textLeft - 6, $ref['r'] + 2))) {
                if (self::startDate($t) === null) {
                    $out['ref'] .= ($out['ref'] === '' ? '' : ' ').$t;
                }
            } else {
                $out['text'] .= ($out['text'] === '' ? '' : ' ').$t;
            }
        }

        return $out;
    }

    /** @param array<string, mixed> $out */
    private function sign(array &$out, string $kind, int $sign): void
    {
        if ($kind === 'balance' && $sign < 0 && $out['balance'] instanceof BigDecimal && ! $out['balance']->isNegative()) {
            $out['balance'] = $out['balance']->negated();
        } elseif ($kind === 'amount') {
            $out['sign'] = $sign;
        }
    }

    /** @param Word $w */
    private function moneyColumn(array $w, bool $decimals): ?string
    {
        $best = null;
        $bestGap = null;
        foreach (['debit', 'credit', 'amount', 'balance'] as $kind) {
            $c = $this->columns[$kind] ?? null;
            if ($c === null) {
                continue;
            }
            $gap = max(0.0, $c['x'] - $w['r'], $w['x'] - $c['r']);
            // Both headings can touch a wide figure: then the nearer right edge wins.
            $gap = $gap > 0 ? 1000 + $gap : min(abs($c['r'] - $w['r']), abs($c['x'] - $w['x']));
            if ($bestGap === null || $gap < $bestGap) {
                $best = $kind;
                $bestGap = $gap;
            }
        }
        if ($bestGap === null || $bestGap > 1000 + ($decimals ? 45 : 0)) {
            return null;
        }

        return $best;
    }

    /**
     * Text rows go to their entry. Some banks centre the date and figures beside wrapped text, so text above the first
     * entry means that each row belongs to the nearest entry, not to the one before.
     *
     * @param  list<array{y: float, h: float, page: int, t: string, ref: string}>  $orphans
     */
    private function attach(array $orphans): void
    {
        if ($this->drafts === []) {
            return;
        }
        $first = $this->drafts[0];
        $centred = array_filter($orphans, fn (array $o): bool => $o['page'] === $first['page'] && $o['y'] > $first['y'] && 6 * $o['h'] > $o['y'] - $first['y']) !== [];
        foreach ($orphans as $o) {
            $best = null;
            foreach ($this->drafts as $i => $d) {
                $before = $d['page'] < $o['page'] || ($d['page'] === $o['page'] && $d['y'] >= $o['y']);
                if (! $centred) {
                    if (! $before) {
                        break;
                    }
                    $best = $i;
                } elseif ($d['page'] === $o['page'] && ($best === null || abs($d['y'] - $o['y']) < abs($this->drafts[$best]['y'] - $o['y']))) {
                    $best = $i;
                }
            }
            if ($best === null) {
                continue;
            }
            if ($o['t'] !== '') {
                $this->drafts[$best]['text'][] = ['y' => $o['y'] - 100000 * ($o['page'] - $this->drafts[$best]['page']), 't' => $o['t']];
            }
            if ($o['ref'] !== '') {
                $this->drafts[$best]['ref'] .= ($this->drafts[$best]['ref'] === '' ? '' : ' ').$o['ref'];
            }
        }
    }

    /** Dates printed once for several entries, or without a year. */
    private function fillDates(): void
    {
        $year = null;
        foreach ($this->drafts as $d) {
            $year ??= $d['date'] !== null ? substr($d['date'], 0, 4) : null;
        }
        $last = null;
        foreach ($this->drafts as $i => $d) {
            if ($d['date'] === null && $d['day'] !== null && $year !== null) {
                $d['date'] = self::date($d['day'].' '.($last !== null ? substr($last, 0, 4) : $year));
            }
            $last = $this->drafts[$i]['date'] = $d['date'] ?? $last;
        }
        $this->drafts = array_values(array_filter($this->drafts, fn (array $d): bool => $d['date'] !== null));
    }

    /** Oldest first, with each amount checked against the running balance. @return list<Line> */
    private function prove(): array
    {
        $drafts = $this->drafts;
        if ($drafts === []) {
            return [];
        }
        $forward = $this->fits($drafts);
        $reversed = array_reverse($drafts);
        $backward = $this->fits($reversed);
        if ($backward > $forward || ($backward === $forward && (string) $drafts[0]['date'] > (string) $reversed[0]['date'])) {
            $drafts = $reversed;
        }

        $previous = $this->opening;
        $lines = [];
        foreach ($drafts as $n => $d) {
            [$amount, $in] = self::amount($d);
            $ok = null;
            if ($d['balance'] !== null && $previous !== null) {
                $change = $d['balance']->minus($previous);
                $ok = $change->abs()->isEqualTo($amount);
                if ($ok) {
                    $in = $change->isPositive();
                }
                if (! $ok && $n === 0) {
                    $ok = null; // the "opening balance" found belongs to something else
                    $this->opening = null;
                }
            }
            if ($n === 0 && $this->opening === null && $d['balance'] !== null) {
                $this->opening = $in ? $d['balance']->minus($amount) : $d['balance']->plus($amount);
            }
            $previous = $d['balance'] ?? ($previous === null ? null : ($in ? $previous->plus($amount) : $previous->minus($amount)));
            usort($d['text'], fn (array $a, array $b): int => $b['y'] <=> $a['y']);
            $text = trim((string) preg_replace('/\s+/u', ' ', implode(' ', array_column($d['text'], 't'))));
            $ref = trim($d['ref'], ' -');
            $lines[] = [
                'date' => (string) $d['date'],
                'narration' => mb_substr($text !== '' ? $text : ($ref !== '' ? $ref : 'Bank entry'), 0, 500),
                'reference' => $ref === '' ? null : mb_substr($ref, 0, 50),
                'withdrawal' => $in ? '0.00' : Money::str($amount),
                'deposit' => $in ? Money::str($amount) : '0.00',
                'balance' => $d['balance'] !== null ? Money::str($d['balance']) : null,
                'balance_ok' => $ok,
            ];
        }

        return $lines;
    }

    /** @param list<Draft> $drafts */
    private function fits(array $drafts): int
    {
        $n = 0;
        foreach ($drafts as $i => $d) {
            $before = $i === 0 ? $this->opening : $drafts[$i - 1]['balance'];
            if ($before !== null && $d['balance'] !== null && $d['balance']->minus($before)->abs()->isEqualTo(self::amount($d)[0])) {
                $n++;
            }
        }

        return $n;
    }

    /** @param Draft $d @return array{0: BigDecimal, 1: bool} amount and whether it is money in, as printed */
    private static function amount(array $d): array
    {
        if ($d['credit'] !== null && ! $d['credit']->isZero()) {
            return [$d['credit'], true];
        }
        if ($d['debit'] !== null && ! $d['debit']->isZero()) {
            return [$d['debit'], false];
        }

        return [$d['amount'] ?? BigDecimal::zero(), $d['sign'] === 1];
    }

    /** Date at the start of a row: [date, day without year, words used]. @return array{0: ?string, 1: ?string, 2: int}|null */
    private static function startDate(string $text): ?array
    {
        $day = '(?:0?[1-9]|[12]\d|3[01])';
        $full = $day.'[\/.-](?:0?[1-9]|1[0-2])[\/.-](?:20\d{2}|\d{2})(?!\d)|20\d{2}-\d{2}-\d{2}|'.$day.'[ \/.-]?(?:'.self::MONTHS.')[a-z]*[ \/.,\'-]*(?:20\d{2}|\d{2})(?![\d,.:]|[ -](?:'.self::MONTHS.'))|(?:'.self::MONTHS.')[a-z]* '.$day.',? 20\d{2}';
        if (preg_match('/^((?:\d{1,5} )?)('.$full.')/i', $text, $m) === 1) {
            $date = self::date($m[2]);

            return $date === null ? null : [$date, null, self::wordsIn($m[0], $text)];
        }
        if (preg_match('/^((?:\d{1,5} )?)('.$day.'[ -](?:'.self::MONTHS.'))(?![a-z])/i', $text, $m) === 1) {
            return [null, $m[2], self::wordsIn($m[0], $text)];
        }

        return null;
    }

    private static function wordsIn(string $match, string $text): int
    {
        // "01/04/2026(10:15)" is one word: count up to the end of the word the date ends in.
        $end = strpos($text, ' ', strlen(rtrim($match)));

        return substr_count($end === false ? $text : substr($text, 0, $end), ' ') + 1;
    }

    public static function date(string $text): ?string
    {
        $t = trim($text);
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $t, $m) === 1) {
            [$y, $mo, $d] = [(int) $m[1], (int) $m[2], (int) $m[3]];
        } elseif (preg_match('/^(\d{1,2})[\/.-](\d{1,2})[\/.-](\d{2,4})$/', $t, $m) === 1) {
            [$d, $mo, $y] = [(int) $m[1], (int) $m[2], (int) $m[3]];
        } elseif (preg_match('/^(\d{1,2})[ \/.-]?([a-z]{3})[a-z]*[ \/.,\'-]*(\d{2,4})$/i', $t, $m) === 1) {
            [$d, $mo, $y] = [(int) $m[1], self::month($m[2]), (int) $m[3]];
        } elseif (preg_match('/^([a-z]{3})[a-z]* (\d{1,2}),? (\d{4})$/i', $t, $m) === 1) {
            [$d, $mo, $y] = [(int) $m[2], self::month($m[1]), (int) $m[3]];
        } else {
            return null;
        }
        $y += $y < 100 ? 2000 : 0;

        return checkdate($mo, $d, $y) ? CarbonImmutable::create($y, $mo, $d)->toDateString() : null;
    }

    private static function month(string $name): int
    {
        $at = array_search(strtolower($name), explode('|', self::MONTHS), true);

        return $at === false ? 0 : $at + 1;
    }
}
