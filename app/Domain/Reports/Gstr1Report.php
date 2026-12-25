<?php

declare(strict_types=1);

namespace App\Domain\Reports;

use App\Domain\Gst\Returns\Gstr1;
use App\Domain\Gst\Returns\GstStates;
use App\Support\Money;

/** GSTR-1 and IFF: a summary of the tables, or one table line by line (filter return_table). */
final class Gstr1Report extends GstReturnReport implements PortalFileReport
{
    private const TAX = [
        ['key' => 'taxable', 'label' => 'Taxable', 'type' => 'money'],
        ['key' => 'igst', 'label' => 'IGST', 'type' => 'money'],
        ['key' => 'cgst', 'label' => 'CGST', 'type' => 'money'],
        ['key' => 'sgst', 'label' => 'SGST', 'type' => 'money'],
    ];

    public function key(): string
    {
        return 'gstr-1';
    }

    public function title(): string
    {
        return 'GSTR-1';
    }

    public function columns(array $filters): array
    {
        $text = fn (string $key, string $label): array => ['key' => $key, 'label' => $label, 'type' => 'text'];
        $table = $filters['return_table'] ?? null;

        return match ($table) {
            'b2b', 'cdnr', 'b2cl', 'cdnur' => [
                ['key' => 'date', 'label' => 'Date', 'type' => 'date'],
                $text('number', str_starts_with($table, 'cd') ? 'Note No' : 'Invoice No'),
                $text('party', 'Customer'),
                ...(in_array($table, ['b2b', 'cdnr'], true) ? [$text('gstin', 'GSTIN')] : []),
                $text('pos_label', 'Place of supply'),
                $text('rate_label', 'GST %'),
                ...self::TAX,
                ['key' => 'value', 'label' => 'Bill value', 'type' => 'money'],
            ],
            'b2cs' => [$text('supply', 'Supply'), $text('pos_label', 'Place of supply'), $text('rate_label', 'GST %'), ...self::TAX],
            'nil' => [$text('supply', 'Supply'), ['key' => 'taxable', 'label' => 'Nil rated and exempt', 'type' => 'money']],
            'hsn_b2b', 'hsn_b2c' => [$text('hsn', 'HSN/SAC'), $text('uqc', 'Unit'), $text('rate_label', 'GST %'), ['key' => 'qty', 'label' => 'Quantity', 'type' => 'qty'], ...self::TAX],
            'docs' => [
                $text('document', 'Document'), $text('from', 'From'), $text('to', 'To'),
                ['key' => 'total', 'label' => 'Total', 'type' => 'int'], ['key' => 'cancelled', 'label' => 'Cancelled', 'type' => 'int'], ['key' => 'net', 'label' => 'Net issued', 'type' => 'int'],
            ],
            default => [$text('table', 'Table'), ['key' => 'count', 'label' => 'Records', 'type' => 'int'], ...self::TAX],
        };
    }

    protected function rows(array $f): array
    {
        $return = new Gstr1($this->company(), $this->period($f));
        $this->notes = $return->notes();
        $table = (string) ($f['return_table'] ?? '');
        if (! isset($return->tables()[$table])) {
            return $this->summary($return);
        }
        $seen = [];
        $rows = [];
        foreach ($return->table($table) as $r) {
            if (isset($r['voucher_id'])) {
                // A bill with two GST rates has two lines; its value is shown (and added up) once.
                $r['value'] = isset($seen[$r['voucher_id']]) ? null : $r['value'];
                $seen[$r['voucher_id']] = true;
            }
            $rows[] = $r + (isset($r['pos']) ? ['pos_label' => GstStates::label($r['pos'])] : []) + (isset($r['rate']) ? ['rate_label' => self::rate($r['rate'])] : []);
        }
        if ($table === 'docs') {
            return [$rows, ['total' => (string) array_sum(array_column($rows, 'total')), 'cancelled' => (string) array_sum(array_column($rows, 'cancelled')), 'net' => (string) array_sum(array_column($rows, 'net'))]];
        }
        $totals = self::totalsOf($rows, $table === 'nil' ? ['taxable'] : ['taxable', 'igst', 'cgst', 'sgst', ...($seen !== [] ? ['value'] : [])]);

        return [$rows, $totals];
    }

    /** @return array{0: list<array<string, mixed>>, 1: array<string, mixed>} */
    private function summary(Gstr1 $return): array
    {
        $rows = [];
        $total = array_fill_keys(['taxable', 'igst', 'cgst', 'sgst'], Money::zero());
        foreach ($return->tables() as $key => $label) {
            $lines = $return->table($key);
            $sums = $key === 'docs' ? [] : self::totalsOf($lines, ['taxable', 'igst', 'cgst', 'sgst']);
            $bills = array_filter(array_column($lines, 'voucher_id'));
            $rows[] = ['return_table' => $key, 'table' => $label, 'count' => (string) ($bills !== [] ? count(array_unique($bills)) : ($key === 'docs' ? array_sum(array_column($lines, 'net')) : count($lines)))] + $sums;
            // Turnover: notes are taken off, and the HSN tables repeat the same sales.
            if (! str_starts_with($key, 'hsn')) {
                foreach ($sums as $k => $v) {
                    $total[$k] = str_starts_with($key, 'cd') ? $total[$k]->minus($v) : $total[$k]->plus($v);
                }
            }
        }

        return [$rows, array_map(fn ($v): string => Money::str($v), $total)];
    }

    private static function rate(string $rate): string
    {
        return rtrim(rtrim($rate, '0'), '.').'%';
    }

    public function portalFile(array $filters): array
    {
        $return = new Gstr1($this->company(), $this->period($filters));

        return ['name' => $return->fileName(), 'json' => $return->json()];
    }
}
