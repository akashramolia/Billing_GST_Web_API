<?php

declare(strict_types=1);

namespace App\Exports;

use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithColumnFormatting;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithTitle;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;

/** Generic XLSX export for any Report (numbers stay numbers; formula injection blocked). */
final class ReportExport implements FromArray, ShouldAutoSize, WithColumnFormatting, WithHeadings, WithTitle
{
    /**
     * @param  list<array<string, mixed>>  $rows
     * @param  array<string, mixed>  $meta
     */
    public function __construct(private readonly array $rows, private readonly array $meta) {}

    public function title(): string
    {
        return substr((string) ($this->meta['title'] ?? 'Report'), 0, 31);
    }

    public function headings(): array
    {
        return array_column($this->meta['columns'], 'label');
    }

    public function array(): array
    {
        $out = [];
        foreach ($this->rows as $row) {
            $line = [];
            foreach ($this->meta['columns'] as $c) {
                $line[] = self::cell($row[$c['key']] ?? null, $c['type']);
            }
            $out[] = $line;
        }
        $totals = $this->meta['totals'] ?? [];
        if ($totals !== []) {
            $line = [];
            foreach ($this->meta['columns'] as $i => $c) {
                $line[] = $i === 0 ? 'Total' : (isset($totals[$c['key']]) && is_scalar($totals[$c['key']]) ? self::cell($totals[$c['key']], $c['type']) : null);
            }
            $out[] = $line;
        }

        return $out;
    }

    public function columnFormats(): array
    {
        $formats = [];
        foreach ($this->meta['columns'] as $i => $c) {
            $col = Coordinate::stringFromColumnIndex($i + 1);
            $formats[$col] = match ($c['type']) {
                'money' => '#,##,##0.00',
                'qty' => '#,##0.000',
                default => '@',
            };
        }

        return $formats;
    }

    private static function cell(mixed $v, string $type): mixed
    {
        if ($v === null) {
            return null;
        }
        if (in_array($type, ['money', 'qty', 'int'], true) && is_numeric($v)) {
            return $type === 'int' ? (int) $v : (float) $v; // XLSX cells only; display precision only.
        }
        $s = (string) $v;
        if ($s !== '' && in_array($s[0], ['=', '+', '-', '@'], true)) {
            $s = "'".$s; // SECURITY §4 formula injection
        }

        return $s;
    }
}
