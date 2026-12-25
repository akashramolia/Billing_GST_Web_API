<?php

declare(strict_types=1);

namespace App\Domain\Reports;

use App\Support\Money;

/**
 * Headline tiles for a report (meta.summary): shown above the web table, on the app's summary card
 * and in the PDF. Built only from the report's own totals, so it never disagrees with the totals row.
 * The first tile is the highlighted one.
 */
final class ReportSummary
{
    /** Totals that count as the report's main amount, in order of preference (also bolded in tables). */
    public const MAIN = ['total', 'invoice_value', 'amount', 'balance', 'pending', 'value'];

    /**
     * @param  list<array{key: string, label: string, type: string}>  $columns
     * @param  array<string, mixed>  $totals
     * @return list<array{key: string, label: string, value: string, type: string, sub?: string}>
     */
    public static function build(array $columns, array $totals): array
    {
        $t = array_filter($totals, fn ($v) => is_scalar($v) && $v !== '');
        if ($t === []) {
            return [];
        }
        $labels = array_column($columns, 'label', 'key');
        $types = array_column($columns, 'type', 'key');

        // Final accounts and ledger-type reports have their own headline figures.
        if (isset($t['assets'], $t['liabilities'])) {
            $np = Money::of((string) ($t['net_profit'] ?? '0'));

            return self::compact([
                self::tile('assets', 'Total assets', (string) $t['assets']),
                self::tile('liabilities', 'Total liabilities', (string) $t['liabilities']),
                isset($t['net_profit']) ? self::tile('net_profit', $np->isNegative() ? 'Net loss' : 'Net profit', (string) $np->abs()) : null,
                isset($t['closing_stock']) ? self::tile('closing_stock', 'Closing stock', (string) $t['closing_stock']) : null,
            ]);
        }
        if (isset($t['net_profit'])) {
            $np = Money::of((string) $t['net_profit']);

            return self::compact([
                self::tile('net_profit', $np->isNegative() ? 'Net loss' : 'Net profit', (string) $np->abs()),
                isset($t['gross_profit']) ? self::tile('gross_profit', Money::of((string) $t['gross_profit'])->isNegative() ? 'Gross loss' : 'Gross profit', (string) Money::of((string) $t['gross_profit'])->abs()) : null,
                isset($t['opening_stock']) ? self::tile('opening_stock', 'Opening stock', (string) $t['opening_stock']) : null,
                isset($t['closing_stock']) ? self::tile('closing_stock', 'Closing stock', (string) $t['closing_stock']) : null,
            ]);
        }
        if (isset($t['opening'], $t['closing'])) {
            return self::compact([
                self::tile('closing', 'Closing balance', (string) ($t['closing_label'] ?? self::drcr((string) $t['closing'])), 'text'),
                self::tile('opening', 'Opening balance', self::drcr((string) $t['opening']), 'text'),
                isset($t['debit']) ? self::tile('debit', 'Total debit', (string) $t['debit']) : null,
                isset($t['credit']) ? self::tile('credit', 'Total credit', (string) $t['credit']) : null,
            ]);
        }

        if (isset($t['balance'], $t['age_90'])) {
            // Outstanding with ageing: the total, then the oldest buckets first.
            return self::compact([
                self::tile('balance', (string) ($labels['balance'] ?? 'Outstanding'), (string) $t['balance']),
                self::tile('age_90', 'Over 90 days', (string) $t['age_90']),
                isset($t['age_61_90']) ? self::tile('age_61_90', '61–90 days', (string) $t['age_61_90']) : null,
                isset($t['age_31_60']) ? self::tile('age_31_60', '31–60 days', (string) $t['age_31_60']) : null,
            ]);
        }

        $tiles = [];
        $used = [];
        foreach (self::MAIN as $k) {
            if (isset($t[$k]) && ($types[$k] ?? 'money') === 'money') {
                $label = $labels[$k] ?? ucfirst($k);
                $tiles[] = self::tile($k, $label === 'Total' ? 'Total amount' : $label, (string) $t[$k]);
                $used[] = $k;
                break;
            }
        }
        if (isset($t['taxable'])) {
            $tiles[] = self::tile('taxable', 'Taxable value', (string) $t['taxable']);
            $used[] = 'taxable';
        }
        $taxKeys = array_values(array_filter(['cgst', 'sgst', 'igst'], fn ($k) => isset($t[$k])));
        if ($taxKeys !== []) {
            $gst = isset($t['total_gst']) ? Money::of((string) $t['total_gst']) : Money::sum(array_map(fn ($k) => (string) $t[$k], $taxKeys));
            $sub = implode(' · ', array_map(fn ($k) => strtoupper($k).' '.Money::format((string) $t[$k]), $taxKeys));
            $tiles[] = self::tile('total_gst', 'Total GST', Money::str($gst), 'money', $sub);
            array_push($used, 'cgst', 'sgst', 'igst', 'total_gst');
        }
        $qtyKey = isset($t['qty']) ? 'qty' : null;
        foreach ($t as $k => $v) {
            if ($qtyKey === null && ($types[$k] ?? null) === 'qty') {
                $qtyKey = $k;
            }
        }
        if ($qtyKey !== null) {
            $sub = isset($t['qty_sold'], $t['qty_returned']) && $qtyKey === 'qty'
                ? Money::format((string) $t['qty_sold'], 0).(($labels['qty_sold'] ?? '') === 'Qty Bought' ? ' bought · ' : ' sold · ').Money::format((string) $t['qty_returned'], 0).' returned'
                : null;
            $tiles[] = self::tile($qtyKey, $qtyKey === 'qty' && isset($t['qty_sold']) ? 'Net quantity' : self::totalLabel($labels[$qtyKey] ?? 'Quantity'), (string) $t[$qtyKey], 'qty', $sub);
            array_push($used, $qtyKey, 'qty_sold', 'qty_returned');
        }
        if (isset($t['count']) && count($tiles) < 4) {
            $tiles[] = self::tile('count', (string) ($labels['count'] ?? 'Vouchers'), (string) $t['count'], 'int');
            $used[] = 'count';
        }
        $used[] = 'round_off'; // never a headline figure
        // Anything else with a column (debit/credit, ageing buckets, counts), in column order.
        foreach ($columns as $c) {
            if (count($tiles) >= 4) {
                break;
            }
            $k = $c['key'];
            if (isset($t[$k]) && ! in_array($k, $used, true) && in_array($c['type'], ['money', 'int', 'qty'], true)) {
                $tiles[] = self::tile($k, self::totalLabel($c['label']), (string) $t[$k], $c['type']);
                $used[] = $k;
            }
        }
        if (isset($t['debit'], $t['credit']) && count(array_intersect(['debit', 'credit'], $used)) === 2 && count($tiles) < 4) {
            $diff = Money::of((string) $t['debit'])->minus(Money::of((string) $t['credit']));
            $tiles[] = self::tile('difference', 'Difference', Money::str($diff->abs()));
        }

        return array_slice($tiles, 0, 4);
    }

    /**
     * @param  list<?array{key: string, label: string, value: string, type: string, sub?: string}>  $tiles
     * @return list<array{key: string, label: string, value: string, type: string, sub?: string}>
     */
    private static function compact(array $tiles): array
    {
        return array_slice(array_values(array_filter($tiles)), 0, 4);
    }

    /** @return array{key: string, label: string, value: string, type: string, sub?: string} */
    private static function tile(string $key, string $label, string $value, string $type = 'money', ?string $sub = null): array
    {
        $out = ['key' => $key, 'label' => $label, 'value' => $value, 'type' => $type];
        if ($sub !== null && $sub !== '') {
            $out['sub'] = $sub;
        }

        return $out;
    }

    private static function totalLabel(string $label): string
    {
        $l = strtolower($label);

        return str_starts_with($l, 'total') ? $label : 'Total '.$l;
    }

    private static function drcr(string $signed): string
    {
        $d = Money::of($signed);

        return Money::format((string) $d->abs()).($d->isNegative() ? ' Cr' : ' Dr');
    }
}
