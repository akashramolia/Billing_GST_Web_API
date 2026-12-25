<?php

declare(strict_types=1);

namespace App\Domain\Purchases;

use App\Domain\BankStatements\StatementPdf;
use App\Domain\Exceptions\DomainException;
use App\Domain\Gst\GstCalculator;
use App\Domain\Gst\GstinValidator;
use App\Domain\Gst\LineInput;
use App\Models\GstRate;
use App\Support\Money;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

/**
 * Reads a supplier's bill of any layout (module 29). It finds the heading row of the item table (Product, HSN, Qty,
 * Rate, GST %, Amount under any of their names), puts each figure under the nearest heading and proves every line with
 * qty × rate = amount. The totals printed below are only read to compare; our own GST engine works out the bill.
 *
 * Positions on the page are floats; money, quantities and rates are BigDecimal.
 *
 * @phpstan-import-type Word from StatementPdf
 * @phpstan-import-type Row from StatementPdf
 *
 * @phpstan-type PageRow array{y: float, h: float, words: list<Word>, page: int}
 * @phpstan-type Column array{kind: string, x: float, r: float}
 * @phpstan-type Draft array{name: string, lines: list<string>, r: float, y: float, page: int, hsn: ?string, unit: ?string, qty: ?BigDecimal, rate: ?BigDecimal, disc: ?BigDecimal, gst: ?BigDecimal, maybe: ?BigDecimal, taxable: ?BigDecimal, amounts: list<BigDecimal>, all: list<BigDecimal>, charge: bool}
 * @phpstan-type Item array{name: string, description: ?string, hsn_sac: ?string, unit: ?string, qty: string, rate: string, discount_pct: string, gst_rate: ?string, amount: string, charge: bool}
 * @phpstan-type Bill array{supplier: array{name: ?string, gstin: ?string, address: ?string, pincode: ?string}, buyer_gstins: list<string>, bill_no: ?string, bill_date: ?string, items: list<Item>, printed: array{taxable: ?string, cgst: ?string, sgst: ?string, igst: ?string, total: ?string, totals: list<string>}}
 */
final class BillParser
{
    private const GSTIN = '/(?<![A-Z0-9])\d{2}[A-Z]{5}\d{4}[A-Z][1-9A-Z]Z[0-9A-Z](?![A-Z0-9])/';

    private const NUMBER = '/^\(?-?(?:₹|rs\.?|inr)?\s*(\d{1,3}(?:,\d{2,3})+|\d+)(\.\d+)?(%)?\)?([a-z]{1,6}\.?)?$/iu';

    private const MONTHS = ['jan' => 1, 'feb' => 2, 'mar' => 3, 'apr' => 4, 'may' => 5, 'jun' => 6, 'jul' => 7, 'aug' => 8, 'sep' => 9, 'oct' => 10, 'nov' => 11, 'dec' => 12];

    private const DATE = '/(?<!\d)(\d{4})-(\d{2})-(\d{2})(?!\d)|(?<!\d)(\d{1,2})(?:st|nd|rd|th)?\s?[\/. \-]\s?(\d{1,2}|[a-z]{3,9})\.?,?\s?[\/. \-]?\s?(\d{4}|\d{2})(?!\d)/i';

    private const CHARGE = '/freight|packing|p\s?&\s?f\b|forw[ao]r?ding|cartage|transport(ation)? ch|(?:un)?loading(?:\s*(?:&|and)\s*(?:un)?loading)?|courier|delivery ch|insurance|handling|labour ch|other ch/i';

    private const TAX_ROW = '/^\W*(?:(?:output|input|add|less|total)\b\W*)*(?:cgst|sgst|igst|utgst|gst\b|cess|central tax|state tax|integrated tax|tcs|round)/i';

    private const TABLE_END = '/^\W*(?:sub\W*total|grand total|net (?:amount|payable|total)|total|taxable|amount (?:chargeable|in words|payable)|invoice (?:value|total)|bank\b|gstin|terms|declaration|e\s?\.?\s?&\s?\.?o|rupees|in words|for,? |remarks?\b|notes?\b|continued|authori[sz]ed|this is a computer)/i';

    /** Titles that are never the supplier's name. */
    private const NOT_A_NAME = '/invoice|\bmemo\b|original|duplicate|triplicate|recipient|\bcopy\b|\bbill\b|gstin|\bphone\b|\bmob|e-?mail|www\.|\bdate\b|\birn\b|\back\b|challan|page \d|॥|श्री|jay |jai |shree? ganeshay/iu';

    private const BUYER = '/\bm\/s\b|\bbuyer\b|\bbill(?:ed)?\s+to\b|\bconsignee\b|\bship(?:ped)?\s+to\b|\bcustomer\b|\bparty\b|\bdetails? of rec/i';

    /** @var list<PageRow> */
    private array $rows = [];

    public function __construct(private readonly GstCalculator $gst) {}

    /**
     * @param  string|null  $ownGstin  GSTIN of the company the bill is entered in: never the supplier
     * @return Bill
     */
    public function parse(StatementPdf $pdf, ?string $ownGstin, ?string $ownName = null): array
    {
        if (! $pdf->hasText()) {
            throw new DomainException('This PDF is a scanned picture or photo, so it cannot be read. Ask the supplier for the PDF made by their billing software.', 'BILL_SCANNED');
        }
        $this->rows = [];
        $seen = [];
        foreach ($pdf->pages as $page => $rows) {
            // The original, duplicate and triplicate copies of one bill are often in one file.
            $text = strtolower((string) preg_replace('/original|duplicate|triplicate|quadruplicate|extra|copy|for|recipient|transporter|supplier|buyer|seller|page|of|\W/i', '', implode(' ', array_map(StatementPdf::text(...), $rows))));
            if (isset($seen[$text])) {
                continue;
            }
            $seen[$text] = true;
            foreach ($rows as $row) {
                $this->rows[] = ['y' => $row['y'], 'h' => $row['h'], 'words' => $row['words'], 'page' => $page];
            }
        }

        [$drafts, $tableFrom] = $this->table();
        $printed = $this->totals($tableFrom);
        $items = $this->items($drafts, $printed);
        if ($items === []) {
            throw new DomainException('No products were found in this PDF. Check that it is a purchase bill with quantity, rate and amount columns.', 'BILL_EMPTY');
        }
        [$supplierGstin, $others] = $this->gstins($ownGstin);

        return [
            'supplier' => ['gstin' => $supplierGstin] + $this->supplier($tableFrom, $ownName),
            'buyer_gstins' => $others,
            'bill_no' => $this->billNumber($tableFrom),
            'bill_date' => $this->billDate($tableFrom),
            'items' => $items,
            'printed' => [
                'taxable' => $printed['taxable'] === null ? null : Money::str($printed['taxable']),
                'cgst' => self::sum($printed['cgst']), 'sgst' => self::sum($printed['sgst']), 'igst' => self::sum($printed['igst']),
                'total' => $printed['total'] === null ? null : Money::str($printed['total']),
                'totals' => array_map(Money::str(...), $printed['totals']),
            ],
        ];
    }

    // ---------------------------------------------------------------- item table

    /** @return array{0: list<Draft>, 1: int} the lines and the row of the first heading */
    private function table(): array
    {
        $pages = [];
        foreach ($this->rows as $i => $row) {
            $pages[$row['page']][] = $i;
        }
        $columns = [];
        $open = false;
        $first = null;
        $drafts = [];
        foreach ($pages as $indexes) {
            $heading = $this->heading($indexes);
            if ($heading !== null) {
                [$columns, $from, $to] = $heading;
                $first ??= $from;
            } elseif ($open) {
                $to = $indexes[0] - 1; // a next page without its own heading
            } else {
                continue;
            }
            $open = $this->readRows($columns, $to + 1, $indexes[count($indexes) - 1], $drafts);
        }
        if ($first === null) {
            throw new DomainException('No product table was found in this PDF. Check that it is a purchase bill with product, quantity, rate and amount columns.', 'BILL_EMPTY');
        }

        return [$drafts, $first];
    }

    /**
     * The heading with the most known columns; it can run over three rows.
     *
     * @param  list<int>  $indexes
     * @return array{0: list<Column>, 1: int, 2: int}|null
     */
    private function heading(array $indexes): ?array
    {
        $best = null;
        $most = 0;
        $last = $indexes[count($indexes) - 1];
        foreach ($indexes as $i) {
            $words = [];
            for ($n = $i; $n <= min($i + 2, $last); $n++) {
                $row = $this->rows[$n];
                if (($n > $i && $this->rows[$n - 1]['y'] - $row['y'] > 2.4 * max($row['h'], $this->rows[$n - 1]['h'])) || preg_match('/\d\.\d{2}\b/', StatementPdf::text($row)) === 1) {
                    break;
                }
                foreach ($row['words'] as $w) {
                    $words[] = $w + ['h' => $row['h'], 'row' => $n];
                }
                $columns = self::columns($words);
                $kinds = array_unique(array_column($columns, 'kind'));
                if (in_array('text', $kinds, true) && array_intersect(['amount', 'taxable'], $kinds) !== [] && array_intersect(['qty', 'rate'], $kinds) !== [] && count($columns) > $most) {
                    $most = count($columns);
                    $best = [$columns, $i, $n];
                }
            }
        }

        return $best;
    }

    /**
     * Words side by side or above each other are one heading ("Taxable" over "Value").
     *
     * @param  list<array{t: string, x: float, r: float, h: float, row: int}>  $words
     * @return list<Column>
     */
    private static function columns(array $words): array
    {
        $cells = [];
        foreach ($words as $w) {
            $last = array_key_last($cells);
            if ($last !== null && $cells[$last]['row'] === $w['row'] && 0.75 * $w['h'] > $w['x'] - $cells[$last]['r'] && ! (self::kind($cells[$last]['t']) !== null && self::startsColumn($w['t']))) {
                $cells[$last]['t'] .= ' '.$w['t'];
                $cells[$last]['r'] = $w['r'];
            } else {
                $cells[] = $w;
            }
        }
        $merged = [];
        foreach ($cells as $c) {
            foreach ($merged as $k => $m) {
                $overlap = min($m['r'], $c['r']) - max($m['x'], $c['x']);
                if ($m['row'] !== $c['row'] && $overlap > 0.4 * min($m['r'] - $m['x'], $c['r'] - $c['x'])) {
                    $merged[$k] = ['t' => $m['t'].' '.$c['t'], 'x' => min($m['x'], $c['x']), 'r' => max($m['r'], $c['r'])] + $m;

                    continue 2;
                }
            }
            $merged[] = $c;
        }
        $columns = [];
        foreach ($merged as $c) {
            $kind = self::kind($c['t']);
            if ($kind !== null) {
                $columns[] = ['kind' => $kind, 'x' => $c['x'], 'r' => $c['r']];
            }
        }
        usort($columns, fn (array $a, array $b): int => $a['x'] <=> $b['x']);

        return $columns;
    }

    /** "Rate" right after "Qty" with little space is the next column, but "Rate" after "GST" is not. */
    private static function startsColumn(string $word): bool
    {
        return preg_match('/^(?:hsn|qty|quantity|disc|taxable|cgst|sgst|igst|per|mrp)/i', $word) === 1;
    }

    private static function kind(string $text): ?string
    {
        $t = strtolower($text);

        return match (true) {
            str_contains($t, 'taxable'), str_contains($t, 'assessable') => 'taxable',
            preg_match('/hsn|\bsac\b/', $t) === 1 && preg_match('/desc|partic|product/', $t) !== 1 => 'hsn',
            preg_match('/\bdisc/', $t) === 1 => 'disc',
            preg_match('/cgst|sgst|utgst|igst/', $t, $m) === 1 => $m[0] === 'utgst' ? 'sgst' : $m[0],
            preg_match('/\bmrp\b|batch|\bexp\b|incl|colou?r|\bbundles?\b|\bgrade\b|\bbrand\b/', $t) === 1 => 'other',
            preg_match('/total|amount|\bamt\b/', $t) === 1 && preg_match('/qty|quantity/', $t) !== 1 => preg_match('/\b(?:gst|tax)\b/', $t) === 1 ? 'other' : 'amount',
            preg_match('/\bgst\b|\btax\b|gst%/', $t) === 1 => preg_match('/%|rate/', $t) === 1 ? 'gst' : 'gstmix',
            preg_match('/qty|quantity/', $t) === 1 => 'qty',
            preg_match('/\brate\b|price/', $t) === 1 => 'rate',
            preg_match('/desc|partic|product|\bitems?\b|goods|service/', $t) === 1 => 'text',
            preg_match('/\bvalue\b/', $t) === 1 => 'amount',
            preg_match('/\bunits?\b|\buom\b|^per$/', $t) === 1 => 'unit',
            preg_match('/^\W*(?:s|sr|sl|no|#)\b|^\W*sr?\.?\s?no|^\W*#/', $t) === 1 => 'sr',
            default => null,
        };
    }

    /**
     * @param  list<Column>  $columns
     * @param  list<Draft>  $drafts
     * @return bool whether the table goes on to the next page
     */
    private function readRows(array $columns, int $from, int $to, array &$drafts): bool
    {
        $text = array_values(array_filter($columns, fn (array $c): bool => $c['kind'] === 'text'))[0];
        $after = array_values(array_filter($columns, fn (array $c): bool => $c['x'] > $text['r'] - 1));
        $before = array_values(array_filter($columns, fn (array $c): bool => $c['r'] < $text['x'] + 1));
        $right = $after === [] ? INF : $after[0]['x'];
        $left = $before === [] ? -INF : $before[count($before) - 1]['r'];
        $waiting = [];
        $upper = false; // whether the waiting rows are surely the upper part of a name
        $taxed = false;
        $below = 0; // rows of a name printed around the figures that are still to come
        $edge = $right;
        for ($i = $from; $i <= $to; $i++) {
            $row = $this->rows[$i];
            $c = self::cells($row, $columns, $left, $right);
            $full = StatementPdf::text($row);
            $isItem = $c['amounts'] !== [] || $c['taxable'] !== null ? ($c['qty'] !== null || $c['rate'] !== null) : ($c['qty'] !== null && $c['rate'] !== null);
            if (preg_match(self::TAX_ROW, $c['name'] !== '' ? $c['name'] : $full) === 1 && ! ($isItem && $c['hsn'] !== null)) {
                $taxed = true;

                continue;
            }
            $ends = preg_match(self::TABLE_END, $c['name']) === 1 || preg_match(self::TABLE_END, $full) === 1 || preg_match('/\bsub\W*total\b|\bgrand total\b|\btaxable (?:amount|value)\b/i', $full) === 1;
            if ($ends && ! ($isItem && $c['hsn'] !== null)) {
                return preg_match('/continued/i', $full) === 1;
            }
            $last = array_key_last($drafts);
            $near = $last !== null && $drafts[$last]['page'] === $row['page'] && $drafts[$last]['y'] - $row['y'] < 3.2 * $row['h'];
            if ($isItem && ! $taxed) {
                $below = 0;
                if ($waiting !== [] && ($c['name'] === '' || $upper)) {
                    $below = count($waiting);
                    $c['name'] = trim(implode(' ', $waiting).' '.$c['name']); // figures printed beside the middle of a wrapped name
                }
                $waiting = [];
                $upper = false;
                if ($c['name'] === '') {
                    continue; // totals of the quantity and amount columns
                }
                $drafts[] = ['lines' => [], 'y' => $row['y'], 'page' => $row['page'], 'charge' => false] + $c;
                $edge = min($right, ...array_map(fn (array $w): float => $w['x'] > $c['r'] + 1 ? $w['x'] : INF, $row['words']));
            } elseif ($c['name'] !== '' && ($c['amounts'] !== [] || $c['taxable'] !== null) && ! $taxed && $drafts !== []) {
                if (! str_contains($c['name'], ':') && preg_match('/[a-z]{3}/i', $c['name']) === 1) {
                    $drafts[] = ['lines' => [], 'y' => $row['y'], 'page' => $row['page'], 'charge' => true] + $c; // "Freight 100.00"
                }
            } elseif ($c['name'] !== '' && $c['amounts'] === [] && ! $taxed && $this->belongsBelow($i, $to, $last === null ? INF : $drafts[$last]['y'], $columns, $left, $right)) {
                $waiting = $upper ? [...$waiting, $c['name']] : [$c['name']];
                $upper = true;
                $below = 0;
            } elseif ($c['amounts'] === [] && ($c['name'] !== '' || $c['gst'] !== null || $c['unit'] !== null)) {
                if ($near && ! $taxed) {
                    $drafts[$last]['gst'] ??= $c['gst']; // "(5%)" and "PCS" printed below the figures
                    $drafts[$last]['unit'] ??= $c['unit'];
                    if ($c['name'] === '') {
                        continue;
                    }
                    // The next word would not have fitted: the name went on to a new line. Otherwise it is a note below the name.
                    $firstWord = $row['words'][0];
                    if ($below-- > 0 || $drafts[$last]['lines'] === [] && $drafts[$last]['r'] + 0.4 * $row['h'] + $firstWord['r'] - $firstWord['x'] > $edge - 1.3 * $row['h']) {
                        $drafts[$last]['name'] .= ' '.$c['name'];
                        $drafts[$last]['r'] = $c['r'];
                    } else {
                        $drafts[$last]['lines'][] = $c['name'];
                    }
                    $drafts[$last]['y'] = $row['y'];
                } elseif ($drafts === [] && $c['name'] !== '') {
                    $waiting[] = $c['name'];
                }
            }
        }

        return true;
    }

    /**
     * Whether a text row is the upper part of the next line's name: some designs centre the figures beside a wrapped name.
     *
     * @param  list<Column>  $columns
     */
    private function belongsBelow(int $i, int $to, float $previousY, array $columns, float $left, float $right): bool
    {
        if ($i >= $to || $this->rows[$i]['y'] - $this->rows[$i + 1]['y'] >= $previousY - $this->rows[$i]['y']) {
            return false; // nearer to the line above
        }
        $gap = null; // down to the figures
        for ($n = $i + 1; $n <= min($i + 8, $to); $n++) {
            $c = self::cells($this->rows[$n], $columns, $left, $right);
            if ($gap === null) {
                if ($c['qty'] === null && $c['rate'] === null) {
                    continue;
                }
                if ($c['name'] === '') {
                    return true;
                }
                $gap = $this->rows[$i]['y'] - $this->rows[$n]['y'];
            } elseif ($c['qty'] !== null || $c['rate'] !== null) {
                return false;
            } elseif ($c['name'] !== '' && abs($this->rows[$i]['y'] - $this->rows[$n]['y'] - 2 * $gap) < 0.25 * $gap) {
                return true; // the name goes on as far below the figures as it started above them
            }
        }

        return false;
    }

    /**
     * @param  Row  $row
     * @param  list<Column>  $columns
     * @return array{name: string, r: float, hsn: ?string, unit: ?string, qty: ?BigDecimal, rate: ?BigDecimal, disc: ?BigDecimal, gst: ?BigDecimal, maybe: ?BigDecimal, taxable: ?BigDecimal, amounts: list<BigDecimal>, all: list<BigDecimal>}
     */
    private static function cells(array $row, array $columns, float $left, float $right): array
    {
        $out = ['name' => '', 'r' => 0.0, 'hsn' => null, 'unit' => null, 'qty' => null, 'rate' => null, 'disc' => null, 'gst' => null, 'maybe' => null, 'taxable' => null, 'amounts' => [], 'all' => []];
        $figures = array_values(array_filter($columns, fn (array $c): bool => ! in_array($c['kind'], ['text', 'sr'], true)));
        $taxRates = [];
        $lastText = null;
        $h = $row['h'];
        foreach ($row['words'] as $n => $w) {
            $number = preg_match(self::NUMBER, $w['t'], $m) === 1;
            if ($n === 0 && preg_match('/^\d{1,3}[.)]?$/', $w['t']) === 1 && $w['x'] < $left + 8) {
                continue; // serial number
            }
            $figureOnly = $number && $lastText === null && $w['r'] > $right; // no name on this row, and it reaches under the next heading
            $touches = $lastText !== null && 0.7 * $h > $w['x'] - $lastText;
            if (! $figureOnly && $w['r'] > $left - 2 && ($w['x'] < $right - 1 || ($touches && ! $number))) {
                // A right-aligned figure can start left of its heading.
                $stray = $number && ! $touches && $lastText !== null && $right - $w['r'] < $w['x'] - $lastText && $w['r'] > $right - 3 * $h;
                if (! $stray) {
                    $out['name'] .= ($out['name'] === '' ? '' : ' ').$w['t'];
                    $lastText = $out['r'] = $w['r'];

                    continue;
                }
            }
            if ($w['t'] === '%' || $w['t'] === '₹') {
                continue;
            }
            $kind = self::nearest($w, $figures, $number && preg_match('/^\d{4}(\d{2}(\d{2})?)?$/', $w['t']) === 1);
            if (! $number) {
                if ($out['unit'] === null && $kind !== null && in_array($kind, ['unit', 'qty', 'rate'], true) && preg_match('/^[a-z]{1,8}\.?$/i', $w['t']) === 1) {
                    $out['unit'] = rtrim($w['t'], '.');
                }

                continue;
            }
            if ($kind === null || $kind === 'other') {
                continue;
            }
            if ($kind === 'hsn') {
                $out['hsn'] ??= $w['t'];

                continue;
            }
            $value = BigDecimal::of(str_replace(',', '', $m[1]).($m[2] ?? ''));
            if (! empty($m[4]) && $kind === 'qty') {
                $out['unit'] = rtrim($m[4], '.');
            }
            $percent = ! empty($m[3]) || ($row['words'][$n + 1]['t'] ?? '') === '%';
            if (in_array($kind, ['cgst', 'sgst', 'igst'], true)) {
                if ($percent || ($value->isLessThanOrEqualTo(28) && ! isset($taxRates[$kind]))) {
                    $taxRates[$kind] ??= $value;
                }

                continue;
            }
            if ($kind === 'gstmix' && ! $percent) {
                if ($value->isLessThanOrEqualTo(40)) {
                    $out['maybe'] ??= $value; // a rate, or a small GST amount
                }

                continue;
            }
            if ($percent && in_array($kind, ['rate', 'qty', 'taxable', 'amount', 'unit', 'gstmix'], true)) {
                $out['gst'] ??= $value; // "18%" that stands nearer to the next heading

                continue;
            }
            if ($kind !== 'gst') {
                $out['all'][] = $value;
            }
            if ($kind === 'amount') {
                $out['amounts'][] = $value;
            } elseif (in_array($kind, ['qty', 'rate', 'disc', 'gst', 'taxable'], true)) {
                $out[$kind] ??= $value;
            }
        }
        if ($out['gst'] === null && $taxRates !== []) {
            $out['gst'] = Money::sum($taxRates);
        }

        return $out;
    }

    /** @param Word $w @param list<Column> $columns */
    private static function nearest(array $w, array $columns, bool $hsnLike): ?string
    {
        $best = null;
        $bestGap = null;
        foreach ($columns as $c) {
            if ($c['kind'] === 'hsn' && ! $hsnLike) {
                continue;
            }
            $gap = max(0.0, $c['x'] - $w['r'], $w['x'] - $c['r']);
            $gap = $gap > 0 ? 1000 + $gap : min(abs($c['r'] - $w['r']), abs($c['x'] - $w['x']), abs($c['x'] + $c['r'] - $w['x'] - $w['r']) / 2);
            if ($bestGap === null || $gap < $bestGap) {
                $best = $c['kind'];
                $bestGap = $gap;
            }
        }

        return $bestGap !== null && $bestGap < 1060 ? $best : null;
    }

    // ---------------------------------------------------------------- figures

    /**
     * @param  list<Draft>  $drafts
     * @param  array{taxable: ?BigDecimal, cgst: list<array{?string, BigDecimal}>, sgst: list<array{?string, BigDecimal}>, igst: list<array{?string, BigDecimal}>, total: ?BigDecimal, totals: list<BigDecimal>, charges: list<array{string, BigDecimal}>}  $printed
     * @return list<Item>
     */
    private function items(array $drafts, array &$printed): array
    {
        $rows = [];
        foreach ($drafts as $d) {
            if ($d['charge']) {
                $amount = $d['taxable'] ?? $d['amounts'][0];
                $rows[] = [$d, BigDecimal::one(), $amount, BigDecimal::zero(), $amount, $amount, $amount];

                continue;
            }
            [$qty, $rate, $disc, $net] = self::prove($d);
            if ($qty === null || $rate === null || ! $qty->isPositive()) {
                continue;
            }
            $last = $d['amounts'] === [] ? $net : $d['amounts'][count($d['amounts']) - 1];
            $rows[] = [$d, $qty, $rate, $disc, $d['taxable'] ?? $net, $net, $last];
        }
        if ($rows === []) {
            return [];
        }
        $byHsn = $this->ratesByHsn(array_values(array_unique(array_filter(array_column($drafts, 'hsn')))));
        foreach ($rows as $n => $r) {
            $rows[$n][0]['gst'] = $r[0]['gst'] ?? $byHsn[(string) $r[0]['hsn']] ?? null;
        }
        $rate = $this->oneRate($printed, $rows);
        // Which figure is the amount before GST: the one that adds up to the taxable total printed on the bill.
        $pick = 4;
        if ($printed['taxable'] !== null) {
            foreach ([4, 5, 6] as $k) {
                if (Money::sum(array_column($rows, $k))->isEqualTo($printed['taxable'])) {
                    $pick = $k;
                    break;
                }
            }
            $sum = Money::sum(array_column($rows, $pick));
            if ($printed['charges'] !== [] && ! $sum->isEqualTo($printed['taxable'])) {
                if ($sum->plus(Money::sum(array_column($printed['charges'], 1)))->isEqualTo($printed['taxable'])) {
                    array_push($rows, ...self::chargeRows($printed['charges'], $rate));
                }
            }
            // Rates that include GST: the amount before GST is worked back.
            if (! $sum->isEqualTo($printed['taxable'])) {
                $back = array_map(function (array $r) use ($rate): BigDecimal {
                    $gst = $r[0]['gst'] ?? $rate ?? BigDecimal::zero();

                    return Money::round2($r[6]->multipliedBy(100)->dividedBy($gst->plus(100), 10, RoundingMode::HalfUp));
                }, $rows);
                if (Money::sum($back)->minus($printed['taxable'])->abs()->isLessThan('0.10')) {
                    $pick = 7;
                    foreach ($back as $n => $amount) {
                        $rows[$n][7] = $amount;
                    }
                }
            }
        }
        // No taxable total on the bill: the charges below the table belong to it when only they make up the bill total.
        $tax = Money::sum(array_column([...$printed['cgst'], ...$printed['sgst'], ...$printed['igst']], 1));
        if ($printed['taxable'] === null && $printed['total'] !== null && $printed['charges'] !== [] && $tax->isPositive()) {
            $rest = $printed['total']->minus($tax)->minus(Money::sum(array_column($rows, $pick)));
            if ($rest->minus(Money::sum(array_column($printed['charges'], 1)))->abs()->isLessThan(1)) {
                array_push($rows, ...self::chargeRows($printed['charges'], $rate));
            }
        }

        $items = [];
        foreach ($rows as $r) {
            [$d, $qty, $price, $disc] = $r;
            $net = Money::round2($r[$pick] ?? $r[4]);
            $qty = Money::round3($qty);
            $price = Money::round4($price);
            $in = new LineInput((string) $qty, (string) $price, (string) $disc);
            if (! $this->gst->line($in, false)->taxable->isEqualTo($net)) {
                $disc = BigDecimal::zero();
                $price = Money::of($this->gst->rateForTaxable(new LineInput((string) $qty, '0'), (string) $net));
            }
            $gst = $d['gst'] ?? $rate ?? $d['maybe'];
            $items[] = [
                'name' => mb_substr(trim($d['name']), 0, 150),
                'description' => $d['lines'] === [] ? null : mb_substr(implode(' ', $d['lines']), 0, 255),
                'hsn_sac' => $d['hsn'], 'unit' => $d['unit'],
                'qty' => self::plain($qty), 'rate' => self::plain($price), 'discount_pct' => self::plain($disc),
                'gst_rate' => $gst === null ? null : self::plain($gst),
                'amount' => Money::str($net), 'charge' => $d['charge'] || ChargeLedgers::isCharge($d['name'], $d['hsn']),
            ];
        }

        return $items;
    }

    /**
     * Freight, loading and the like printed below the table, as lines of the bill.
     *
     * @param  list<array{string, BigDecimal}>  $charges
     * @return list<array{0: array{name: string, lines: list<string>, hsn: null, unit: null, gst: ?BigDecimal, maybe: null, charge: true}, 1: BigDecimal, 2: BigDecimal, 3: BigDecimal, 4: BigDecimal, 5: BigDecimal, 6: BigDecimal}>
     */
    private static function chargeRows(array $charges, ?BigDecimal $rate): array
    {
        return array_map(fn (array $c): array => [
            ['name' => $c[0], 'lines' => [], 'hsn' => null, 'unit' => null, 'gst' => $rate, 'maybe' => null, 'charge' => true],
            BigDecimal::one(), $c[1], BigDecimal::zero(), $c[1], $c[1], $c[1],
        ], $charges);
    }

    /**
     * Quantity, rate, discount % and amount of a line, proved with the amount printed.
     *
     * @param  Draft  $d
     * @return array{0: ?BigDecimal, 1: ?BigDecimal, 2: BigDecimal, 3: BigDecimal}
     */
    private static function prove(array $d): array
    {
        $zero = BigDecimal::zero();
        $targets = array_values(array_filter([$d['taxable'], ...$d['amounts']]));
        $is = fn (BigDecimal $v): bool => array_filter($targets, fn (BigDecimal $t): bool => Money::round2($v)->minus($t)->abs()->isLessThanOrEqualTo('0.01')) !== [];
        [$qty, $rate, $disc] = [$d['qty'], $d['rate'], $d['disc'] ?? $zero];
        if ($qty !== null && $rate !== null) {
            $gross = $qty->multipliedBy($rate);
            $percent = $gross->minus($gross->multipliedBy($disc)->dividedBy(100, 10, RoundingMode::HalfUp));
            if ($targets === [] || $is($percent)) {
                return [$qty, $rate, $disc, Money::round2($percent)];
            }
            if ($is($gross->minus($disc))) {
                return [$qty, $rate, $zero, Money::round2($gross->minus($disc))]; // discount in rupees
            }
        }
        // Figures under the wrong heading: find the two whose product is the amount.
        foreach ($d['all'] as $i => $a) {
            foreach ($d['all'] as $j => $b) {
                if ($i < $j && $a->isPositive() && ! $a->isEqualTo(1) && ! $b->isEqualTo(1) && $is($a->multipliedBy($b))) {
                    return [$a, $b, $zero, Money::round2($a->multipliedBy($b))];
                }
            }
        }
        $amount = $targets[0] ?? $zero;
        if ($qty !== null && $qty->isPositive()) {
            return [$qty, $amount->dividedBy($qty, 4, RoundingMode::HalfUp), $zero, $amount];
        }
        if ($rate !== null && $rate->isPositive()) {
            return [$amount->dividedBy($rate, 3, RoundingMode::HalfUp), $rate, $zero, $amount];
        }

        return [null, null, $zero, $amount];
    }

    /**
     * GST % from the tax summary at the foot ("7306 1,128.50 9% 101.57 9% 101.57"): many bills print it only there.
     *
     * @param  list<string>  $codes
     * @return array<string, BigDecimal>
     */
    private function ratesByHsn(array $codes): array
    {
        $rates = [];
        foreach ($this->rows as $row) {
            $code = $row['words'][0]['t'];
            if (! in_array($code, $codes, true) || preg_match_all('/(?<![\d.])(\d{1,2}(?:\.\d+)?)\s?%/', StatementPdf::text($row), $m) === 0) {
                continue;
            }
            $rates[$code][self::plain(Money::sum(array_slice($m[1], 0, 2)))] = Money::sum(array_slice($m[1], 0, 2));
        }

        // The same HSN at two rates cannot be told apart from here.
        return array_map(fn (array $r): BigDecimal => array_values($r)[0], array_filter($rates, fn (array $r): bool => count($r) === 1));
    }

    /**
     * The GST % of the whole bill when the lines do not print it and there is only one.
     *
     * @param  array<string, mixed>  $printed
     * @param  list<array<int, mixed>>  $rows
     */
    private function oneRate(array $printed, array $rows): ?BigDecimal
    {
        $onLines = [];
        foreach ($rows as $r) {
            if ($r[0]['gst'] !== null) {
                $onLines[self::plain($r[0]['gst'])] = $r[0]['gst'];
            }
        }
        if (count($onLines) === 1) {
            return array_values($onLines)[0];
        }
        if (count($onLines) > 1) {
            return null;
        }
        foreach ([['igst', 1], ['cgst', 2]] as [$kind, $times]) {
            $rates = array_values(array_unique(array_filter(array_column($printed[$kind], 0))));
            if (count($printed[$kind]) === 1 && count($rates) === 1) {
                return BigDecimal::of($rates[0])->multipliedBy($times);
            }
        }
        $tax = Money::sum(array_column([...$printed['igst'], ...$printed['cgst'], ...$printed['sgst']], 1));
        $taxable = $printed['taxable'] ?? Money::sum(array_column($rows, 5));
        if ($tax->isZero() || ! $taxable->isPositive()) {
            return $printed['total'] !== null && $printed['total']->minus($taxable)->abs()->isLessThan(1) ? BigDecimal::zero() : null;
        }
        $percent = $tax->multipliedBy(100)->dividedBy($taxable, 4, RoundingMode::HalfUp);
        foreach (array_keys(GstRate::options()) as $allowed) {
            if ($percent->minus($allowed)->abs()->isLessThan('0.1')) {
                return BigDecimal::of($allowed);
            }
        }

        return null;
    }

    /**
     * Figures printed with a label below the heading of the table.
     *
     * @return array{taxable: ?BigDecimal, cgst: list<array{?string, BigDecimal}>, sgst: list<array{?string, BigDecimal}>, igst: list<array{?string, BigDecimal}>, total: ?BigDecimal, totals: list<BigDecimal>, charges: list<array{string, BigDecimal}>}
     */
    private function totals(int $from): array
    {
        $labels = '/(?<sub>sub\W*total)|(?<gsttotal>total\s+(?:gst|tax(?! ?able)|igst|cgst|sgst))|(?<taxable>(?:total\s+)?taxable(?:\s+(?:amount|value|amt))?)|(?<cgst>\bcgst|central tax)|(?<sgst>\b(?:sgst|utgst)|state tax)|(?<igst>\bigst|integrated tax)'
            .'|(?<round>round(?:ed|ing)?\W*(?:off)?)|(?<grand>grand\s*total|net\s+(?:amount|payable|total)|(?:bill|invoice)\s+(?:amount|total|value)|amount\s+payable|total\s+(?:invoice\s+|bill\s+)?(?:amount|value|payable))'
            .'|(?<charge>'.trim(self::CHARGE, '/i').')|(?<words>rupees|in words|chargeable)|(?<total>\btotal\b)/i';
        $out = ['taxable' => null, 'cgst' => [], 'sgst' => [], 'igst' => [], 'total' => null, 'totals' => [], 'charges' => []];
        $sub = null;
        $grand = [];
        for ($i = $from + 1; $i < count($this->rows); $i++) {
            $text = StatementPdf::text($this->rows[$i]);
            // A total too wide for its box goes on to the next row by itself.
            if (preg_match('/\btotal\b[^\d]*$/i', $text) === 1 && preg_match('/^[₹\s]*[\d,]+\.\d{2}$/u', isset($this->rows[$i + 1]) ? StatementPdf::text($this->rows[$i + 1]) : '') === 1) {
                $text .= ' '.StatementPdf::text($this->rows[$i + 1]);
            }
            // A figure drawn a little above or below its label is a row by itself.
            if (preg_match('/\d\.\d{2}(?!\d)/', $text) !== 1 && preg_match($labels, $text) === 1) {
                $text .= $this->figureBeside($i);
            }
            if (preg_match_all($labels, $text, $m, PREG_OFFSET_CAPTURE | PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL) === 0) {
                continue;
            }
            foreach ($m as $n => $hit) {
                $end = $m[$n + 1][0][1] ?? strlen($text);
                $part = substr($text, (int) $hit[0][1] + strlen((string) $hit[0][0]), $end - (int) $hit[0][1] - strlen((string) $hit[0][0]));
                if (preg_match_all('/(?<![\d.,\/-])(\d{1,3}(?:,\d{2,3})+|\d+)(\.\d{1,2})?(?![\d.,\/%]|\s*%)/', $part, $figures, PREG_SET_ORDER) === 0) {
                    continue;
                }
                $figure = $figures[count($figures) - 1];
                if (($figure[2] ?? '') === '' && preg_match('/\d\W*$/', $part) !== 1) {
                    continue;
                }
                $value = BigDecimal::of(str_replace(',', '', $figure[1]).($figure[2] ?? ''));
                $label = array_key_first(array_filter($hit, fn ($g, $k): bool => is_string($k) && $g[0] !== null, ARRAY_FILTER_USE_BOTH));
                if (in_array($label, ['cgst', 'sgst', 'igst'], true)) {
                    $rate = preg_match('/(\d+(?:\.\d+)?)\s*%/', $part, $p) === 1 ? self::plain(BigDecimal::of($p[1])) : null;
                    if (array_filter($out[$label], fn (array $t): bool => $t[0] === $rate && $t[1]->isEqualTo($value)) === []) {
                        $out[$label][] = [$rate, $value];
                    }
                } elseif ($label === 'taxable') {
                    $out['taxable'] = $out['taxable'] === null || $value->isGreaterThan($out['taxable']) ? $value : $out['taxable'];
                } elseif ($label === 'sub') {
                    $sub ??= $value;
                } elseif ($label === 'grand') {
                    $grand[] = $value;
                } elseif ($label === 'total') {
                    $out['totals'][] = $value;
                } elseif ($label === 'charge' && $value->isPositive()) {
                    $out['charges'][] = [ucfirst(trim((string) $hit[0][0].preg_replace('/[^a-z& ].*$/i', '', $part))), $value];
                }
            }
        }
        $max = fn (array $list): ?BigDecimal => array_reduce($list, fn (?BigDecimal $a, BigDecimal $b): BigDecimal => $a === null || $b->isGreaterThan($a) ? $b : $a);
        $out['total'] = $max($grand) ?? $max($out['totals']);
        // A sub total equal to the bill total already has the GST in it.
        $out['taxable'] ??= $sub !== null && $out['total'] !== null && $sub->isEqualTo($out['total']) ? null : $sub;
        $out['totals'] = [...$grand, ...$out['totals']];

        return $out;
    }

    private function figureBeside(int $i): string
    {
        $row = $this->rows[$i];
        foreach ([$i - 1, $i + 1] as $n) {
            $beside = $this->rows[$n] ?? null;
            if ($beside !== null && $beside['page'] === $row['page'] && abs($beside['y'] - $row['y']) < 0.9 * $row['h']
                && preg_match('/^[₹\s]*[\d,]+\.\d{2}$/u', StatementPdf::text($beside)) === 1 && $beside['words'][0]['x'] > $row['words'][0]['x']) {
                return ' '.StatementPdf::text($beside);
            }
        }

        return '';
    }

    /** @param list<array{?string, BigDecimal}> $list */
    private static function sum(array $list): ?string
    {
        return $list === [] ? null : Money::str(Money::sum(array_column($list, 1)));
    }

    private static function plain(BigDecimal $value): string
    {
        return (string) $value->strippedOfTrailingZeros();
    }

    // ---------------------------------------------------------------- head of the bill

    /** @return array{0: ?string, 1: list<string>} the supplier's GSTIN and the others printed */
    private function gstins(?string $own): array
    {
        $found = [];
        $buyerRow = null;
        foreach ($this->rows as $i => $row) {
            $text = StatementPdf::text($row);
            if (preg_match(self::BUYER, $text) === 1) {
                $buyerRow = $i;
            }
            preg_match_all(self::GSTIN, strtoupper($text), $m);
            foreach ($m[0] as $gstin) {
                if (GstinValidator::hasValidChecksum($gstin) && ! isset($found[$gstin])) {
                    $found[$gstin] = $buyerRow !== null && $i - $buyerRow < 12;
                }
            }
        }
        $others = array_filter($found, fn (string $g): bool => $g !== $own, ARRAY_FILTER_USE_KEY);
        asort($others); // not in the buyer's box first
        $supplier = array_key_first($others);
        // One GSTIN that is in the buyer's box, and ours is not on the bill: it is the buyer's.
        if ($supplier !== null && $others[$supplier] && ! isset($found[(string) $own])) {
            $supplier = null;
        }

        return [$supplier, array_values(array_diff(array_keys($found), [$supplier]))];
    }

    /** @return array{name: ?string, address: ?string, pincode: ?string} */
    private function supplier(int $tableFrom, ?string $ownName): array
    {
        $flat = fn (string $s): string => strtolower((string) preg_replace('/[^\p{L}\p{N}]/u', '', $s));
        $own = $flat((string) $ownName);
        // "For, RADHE INDUSTRIES" above the signature is on almost every bill.
        $signed = null;
        foreach (array_reverse($this->rows) as $row) {
            if (preg_match('/(?:^|\s)for\s?[,:]?\s?[-.]?\s*(?:m\/s\.?\s*)?(\p{Lu}[^:]{2,80})$/iu', StatementPdf::text($row), $m) === 1 && preg_match('/^for\s?[,:]|\sfor\s?[,:]|(?:^|\s)for\s+\p{Lu}/iu', StatementPdf::text($row)) === 1
                && preg_match('/recipient|payment|supplier|goods|authori|purpose|transport|^(?:buyer|assessee|seller|office|records?)\W*$/i', $m[1]) !== 1 && $flat($m[1]) !== $own) {
                $signed = trim($m[1], " .,\t");
                break;
            }
        }
        $at = null;
        $size = 0.0;
        foreach (array_slice($this->rows, 0, $tableFrom, true) as $i => $row) {
            $text = StatementPdf::text($row);
            if ($signed !== null && str_contains($flat($text), $flat($signed))) {
                $at = $i;
                break;
            }
            if ($signed === null && preg_match(self::BUYER, $text) === 1) {
                break;
            }
            if ($signed === null && $row['h'] > $size + 0.5 && preg_match(self::NOT_A_NAME, $text) !== 1 && preg_match('/\p{L}{3}/u', $text) === 1 && $flat($text) !== $own) {
                $at = $i;
                $size = $row['h'];
            }
        }
        $name = $signed ?? ($at === null ? null : self::block($this->rows[$at]));
        $address = [];
        for ($i = ($at ?? $tableFrom) + 1; $i < $tableFrom && count($address) < 4; $i++) {
            $text = StatementPdf::text($this->rows[$i]);
            if (preg_match(self::BUYER, $text) === 1 || preg_match('/invoice|gstin|\bmemo\b|\bmob|phone|\bph\b|e-?mail|state name|\bdate/i', $text) === 1) {
                break;
            }
            if ($at === null || $this->rows[$i]['words'][0]['x'] < $this->rows[$at]['words'][0]['x'] + max(60.0, mb_strlen((string) $name) * 0.6 * $this->rows[$at]['h'])) {
                $address[] = self::block($this->rows[$i]); // not the box at the right
            }
        }
        $line = $address === [] ? null : mb_substr(implode(', ', array_map(fn (string $s): string => trim($s, ' ,'), $address)), 0, 500);

        return [
            'name' => $name === null ? null : mb_substr($name, 0, 150), 'address' => $line,
            'pincode' => $line !== null && preg_match('/(?<!\d)([1-9]\d{5}|[1-9]\d{2} \d{3})(?!\d)/', $line, $m) === 1 ? str_replace(' ', '', $m[1]) : null,
        ];
    }

    /** Text of a row up to the first wide space: what stands beside it is another box. @param Row $row */
    private static function block(array $row): string
    {
        $out = '';
        $r = null;
        foreach ($row['words'] as $w) {
            if ($r !== null && 2.5 * $row['h'] < $w['x'] - $r) {
                break;
            }
            $out .= ($out === '' ? '' : ' ').$w['t'];
            $r = $w['r'];
        }

        return $out;
    }

    private function billNumber(int $tableFrom): ?string
    {
        foreach (['/(?<!way )(?<!challan )\b(?:invoice|bill|inv)\s*\.?\s*(?:no|number|num|#)\b\s*\.?/i', '/\b(?:invoice|bill)\s*[#:]/i', '/\b(?:document|doc|voucher)\s*(?:no|number)\b\s*\.?/i'] as $label) {
            foreach ($this->values($label, $tableFrom) as $words) {
                $value = '';
                $r = null;
                foreach ($words as [$w, $h]) {
                    $t = ltrim($w['t'], ':#-');
                    if ($t === '' && $value === '') {
                        continue;
                    }
                    if ($value !== '' && ! (0.7 * $h > $w['x'] - $r && (preg_match('/[\/-]$/', $value) === 1 || preg_match('/^[\/-]/', $t) === 1))) {
                        break;
                    }
                    $value .= $t;
                    $r = $w['r'];
                }
                if (preg_match('/\d/', $value) === 1 && preg_match(self::GSTIN, $value) !== 1) {
                    return mb_substr($value, 0, 50);
                }
            }
        }

        return null;
    }

    private function billDate(int $tableFrom): ?string
    {
        foreach (['/\b(?:invoice|bill|inv)\s*\.?\s*(?:date|dt)\b\.?/i', '/\bdated\b/i', '/(?<!due )(?<!ack )(?<!order )(?<!challan )(?<!l\.r\. )(?<!lr )(?<!po )(?<!supply )(?<!delivery )\bdate\b/i', '/\bdt\b\.?/i'] as $label) {
            foreach ($this->values($label, $tableFrom) as $words) {
                $date = self::date(implode(' ', array_map(fn (array $w): string => $w[0]['t'], array_slice($words, 0, 5))));
                if ($date !== null) {
                    return $date;
                }
            }
        }

        return null;
    }

    /**
     * Words after a label on its row, then the words below it (some designs print the value under the label).
     *
     * @return list<list<array{0: Word, 1: float}>>
     */
    private function values(string $label, int $tableFrom): array
    {
        $out = [];
        // The head of the bill first, then the rest (a few designs print it at the foot).
        foreach ($this->rows as $i => $row) {
            $text = StatementPdf::text($row);
            if (preg_match_all($label, $text, $m, PREG_OFFSET_CAPTURE) === 0) {
                continue;
            }
            foreach ($m[0] as [$hit, $offset]) {
                $position = 0;
                $first = null;
                $right = 0.0;
                $rest = [];
                foreach ($row['words'] as $w) {
                    $end = $position + strlen($w['t']);
                    if ($end > $offset && $position < $offset + strlen($hit)) {
                        $first ??= $w['x'];
                        $right = $w['r'];
                        // "Date:23/08/2026" is one word.
                        $tail = ltrim(substr($w['t'], max(0, $offset + strlen($hit) - $position)), ' .:');
                        if ($tail !== '') {
                            $rest[] = [['t' => $tail] + $w, $row['h']];
                        }
                    } elseif ($position >= $offset + strlen($hit) && $w['x'] - $right < 130) {
                        $rest[] = [$w, $row['h']];
                    }
                    $position = $end + 1;
                }
                if ($rest !== []) {
                    $out[] = $rest;
                }
                for ($n = $i + 1; $n <= min($i + 2, count($this->rows) - 1); $n++) {
                    $below = array_values(array_filter($this->rows[$n]['words'], fn (array $w): bool => $w['x'] > $first - 6 && $w['x'] < $right + 25));
                    if ($below !== [] && $this->rows[$n]['page'] === $row['page'] && 4 * $row['h'] > $row['y'] - $this->rows[$n]['y']) {
                        $out[] = array_map(fn (array $w): array => [$w, $this->rows[$n]['h']], $below);
                    }
                }
            }
        }

        return $out;
    }

    private static function date(string $text): ?string
    {
        if (preg_match(self::DATE, $text, $m, PREG_UNMATCHED_AS_NULL) !== 1) {
            return null;
        }
        if ($m[1] !== null) {
            [$y, $mo, $d] = [(int) $m[1], (int) $m[2], (int) $m[3]];
        } else {
            $d = (int) $m[4];
            $mo = ctype_digit((string) $m[5]) ? (int) $m[5] : (self::MONTHS[strtolower(substr((string) $m[5], 0, 3))] ?? 0);
            $y = (int) $m[6] + (strlen((string) $m[6]) === 2 ? 2000 : 0);
        }

        return $mo > 0 && $y > 2000 && $y < 2100 && checkdate($mo, $d, $y) ? sprintf('%04d-%02d-%02d', $y, $mo, $d) : null;
    }
}
