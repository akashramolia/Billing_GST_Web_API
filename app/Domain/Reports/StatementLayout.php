<?php

declare(strict_types=1);

namespace App\Domain\Reports;

use App\Support\Money;

/**
 * Turns a FinalStatement into printable lines for the web page, PDF and Excel (T-140).
 *
 * Each side becomes a list of lines {text, inner, outer, pct, style, indent, ledger_id}:
 *  - Tally:   [Particulars | inner amount | outer amount] — group name with its total in the outer
 *             column, ledgers indented with amounts in the inner column.
 *  - Miracle: [amount | Particulars] — group name as a heading, ledger amount before its name, the
 *             group total under the amounts.
 * Horizontal pairs the two sides line by line; vertical stacks them.
 */
final class StatementLayout
{
    /**
     * @param  array<string, mixed>  $st
     * @return list<array{title: ?string, rows: list<array{0: ?array<string, mixed>, 1: ?array<string, mixed>}>, totals: array{0: ?string, 1: ?string}}>
     */
    public static function sections(array $st): array
    {
        $vertical = ($st['options']['layout'] ?? 'horizontal') === 'vertical';
        $out = [];
        foreach ($st['sections'] as $s) {
            $left = self::side($s['left'], $st['format']);
            $right = self::side($s['right'], $st['format']);
            if ($vertical) {
                $rows = [];
                $rows[] = [['text' => $st['left_title'], 'style' => 'side', 'indent' => 0], null];
                foreach ($left as $l) {
                    $rows[] = [$l, null];
                }
                $rows[] = [['text' => 'Total '.$st['left_title'], 'style' => 'subtotal', 'indent' => 0, 'outer' => $s['left_total'], 'inner' => $st['format'] === 'miracle' ? $s['left_total'] : null], null];
                $rows[] = [['text' => $st['right_title'], 'style' => 'side', 'indent' => 0], null];
                foreach ($right as $r) {
                    $rows[] = [$r, null];
                }
                $rows[] = [['text' => 'Total '.$st['right_title'], 'style' => 'subtotal', 'indent' => 0, 'outer' => $s['right_total'], 'inner' => $st['format'] === 'miracle' ? $s['right_total'] : null], null];
                $out[] = ['title' => $s['title'], 'rows' => $rows, 'totals' => [null, null]];

                continue;
            }
            $rows = [];
            $n = max(count($left), count($right));
            for ($i = 0; $i < $n; $i++) {
                $rows[] = [$left[$i] ?? null, $right[$i] ?? null];
            }
            $out[] = ['title' => $s['title'], 'rows' => $rows, 'totals' => [$s['left_total'], $s['right_total']]];
        }

        return $out;
    }

    /**
     * @param  list<array<string, mixed>>  $blocks
     * @return list<array<string, mixed>>
     */
    public static function side(array $blocks, string $format): array
    {
        $out = [];
        foreach ($blocks as $bi => $b) {
            if ($format === 'miracle') {
                $hasLines = $b['lines'] !== [];
                $out[] = ['text' => $b['name'], 'style' => 'head', 'indent' => 0, 'inner' => $hasLines ? null : $b['amount'], 'pct' => $hasLines ? null : ($b['percent'] ?? null)];
                foreach ($b['lines'] as $ln) {
                    $out[] = ['text' => $ln['name'], 'style' => 'line', 'indent' => (int) $ln['level'], 'inner' => $ln['amount'], 'pct' => $ln['percent'] ?? null, 'ledger_id' => $ln['ledger_id'] ?? null];
                }
                if ($hasLines) {
                    $out[] = ['text' => $b['total_label'] ?? '', 'style' => 'total', 'indent' => 0, 'inner' => $b['amount'], 'pct' => $b['percent'] ?? null];
                }
                if ($bi < count($blocks) - 1) {
                    $out[] = ['text' => '', 'style' => 'blank', 'indent' => 0];
                }

                continue;
            }
            $out[] = ['text' => $b['name'], 'style' => in_array($b['kind'], ['result', 'carry'], true) ? 'result' : 'head', 'indent' => 0, 'outer' => $b['amount'], 'pct' => $b['percent'] ?? null];
            foreach ($b['lines'] as $ln) {
                $out[] = ['text' => $ln['name'], 'style' => ! empty($ln['is_group']) ? 'sub' : 'line', 'indent' => 1 + (int) $ln['level'], 'inner' => $ln['amount'], 'pct' => $ln['percent'] ?? null, 'ledger_id' => $ln['ledger_id'] ?? null];
            }
            if ($b['lines'] !== [] && $bi < count($blocks) - 1) {
                $out[] = ['text' => '', 'style' => 'blank', 'indent' => 0];
            }
        }

        return $out;
    }

    /** Indian grouping; a negative shows as (-) like Tally and Miracle; nil is blank. */
    public static function fmt(?string $v): string
    {
        if ($v === null || $v === '') {
            return '';
        }
        $m = Money::of($v);
        if ($m->isZero()) {
            return '';
        }

        return ($m->isNegative() ? '(-)' : '').Money::format($m->abs());
    }
}
