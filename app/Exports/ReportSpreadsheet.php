<?php

declare(strict_types=1);

namespace App\Exports;

use App\Domain\Reports\ReportSummary;
use App\Models\Company;
use App\Support\Money;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\PageSetup;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/**
 * Formatted XLSX for any report: title block, coloured header, frozen panes, filter, Indian number
 * format, SUBTOTAL totals row (follows the filter), print setup. Formula injection is blocked (SECURITY §4).
 */
final class ReportSpreadsheet
{
    public const INR = '[>=10000000]##\,##\,##\,##0.00;[>=100000]##\,##\,##0.00;##,##0.00';

    /** Columns with negative values use the plain format: the Indian one above has no room for a minus section. */
    public const SIGNED = '#,##0.00;-#,##0.00';

    public const QTY = '#,##0.###';

    private const NAVY = '0B1460';

    private const BLUE = '1B27C1';

    /** @var array<string, true> money columns with a negative value */
    private array $signed = [];

    /**
     * @param  list<array<string, mixed>>  $rows
     * @param  array<string, mixed>  $meta
     */
    public function build(Company $company, array $rows, array $meta): Spreadsheet
    {
        $book = new Spreadsheet;
        $book->getProperties()->setCreator('Aristo: Billing & GST')->setTitle((string) $meta['title']);
        $book->getDefaultStyle()->getFont()->setName('Calibri')->setSize(10);
        $ws = $book->getActiveSheet();
        $ws->setTitle(self::sheetTitle((string) $meta['title']));
        $ws->setShowGridlines(false);

        $cols = $meta['columns'];
        $n = count($cols) + 1; // + serial number column
        $last = Coordinate::stringFromColumnIndex($n);

        // Title block.
        $ws->mergeCells("A1:{$last}1");
        $ws->setCellValueExplicit('A1', self::safe($company->name), DataType::TYPE_STRING);
        $ws->getStyle('A1')->getFont()->setBold(true)->setSize(15)->getColor()->setRGB(self::NAVY);
        $line2 = trim(ReportExporter::address($company).($company->gstin ? '  ·  GSTIN '.$company->gstin : ''));
        $ws->mergeCells("A2:{$last}2");
        $ws->setCellValueExplicit('A2', self::safe($line2), DataType::TYPE_STRING);
        $ws->getStyle('A2')->getFont()->setSize(9)->getColor()->setRGB('64748B');
        $from = ! empty($meta['filters']['from']) ? date('d-m-Y', (int) strtotime((string) $meta['filters']['from'])) : null;
        $to = ! empty($meta['filters']['to']) ? date('d-m-Y', (int) strtotime((string) $meta['filters']['to'])) : null;
        $period = $from ? "{$from} to {$to}" : ($to ? "As on {$to}" : '');
        $line3 = implode('  ·  ', array_filter([(string) $meta['title'], $period, ! empty($meta['filters']['fy']) ? 'FY '.$meta['filters']['fy'] : null]));
        $ws->mergeCells("A3:{$last}3");
        $ws->setCellValueExplicit('A3', self::safe($line3), DataType::TYPE_STRING);
        $ws->getStyle('A3')->getFont()->setBold(true)->setSize(12)->getColor()->setRGB(self::BLUE);
        $ws->getStyle("A3:{$last}3")->getBorders()->getBottom()->setBorderStyle(Border::BORDER_MEDIUM)->getColor()->setRGB(self::BLUE);

        // Summary line (same headline figures as the screen).
        $r = 4;
        if (! empty($meta['summary'])) {
            $parts = array_map(fn ($s) => $s['label'].': '.($s['type'] === 'money' ? '₹ '.Money::format($s['value']) : $s['value']), $meta['summary']);
            $ws->mergeCells("A4:{$last}4");
            $ws->setCellValueExplicit('A4', self::safe(implode('   |   ', $parts)), DataType::TYPE_STRING);
            $ws->getStyle('A4')->getFont()->setSize(9)->setBold(true)->getColor()->setRGB('334155');
            $r = 5;
        }

        // Header row.
        $head = $r + 1;
        $ws->setCellValue("A{$head}", '#');
        foreach ($cols as $i => $c) {
            $ws->setCellValueExplicit(Coordinate::stringFromColumnIndex($i + 2).$head, (string) $c['label'], DataType::TYPE_STRING);
        }
        $hs = $ws->getStyle("A{$head}:{$last}{$head}");
        $hs->getFont()->setBold(true)->getColor()->setRGB('FFFFFF');
        $hs->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB(self::NAVY);
        $hs->getAlignment()->setVertical(Alignment::VERTICAL_CENTER);
        $ws->getRowDimension($head)->setRowHeight(22);
        $ws->getStyle("A{$head}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);

        // Columns that hold any negative amount (round off, P&L, balances).
        $this->signed = [];
        foreach ($cols as $c) {
            foreach ([...array_column($rows, $c['key']), $meta['totals'][$c['key']] ?? null] as $v) {
                if (is_numeric($v) && str_starts_with(trim((string) $v), '-')) {
                    $this->signed[$c['key']] = true;
                    break;
                }
            }
        }

        // Data rows.
        $row = $head;
        $widths = array_fill(1, $n, 6);
        foreach ($rows as $idx => $data) {
            $row++;
            $ws->setCellValue("A{$row}", $idx + 1);
            foreach ($cols as $i => $c) {
                $col = $i + 2;
                $coord = Coordinate::stringFromColumnIndex($col).$row;
                $v = $data[$c['key']] ?? null;
                $this->put($ws, $coord, $v, $c['type'], $c['key']);
                if ($i === 0 && isset($data['level'])) {
                    $ws->getStyle($coord)->getAlignment()->setIndent(2 * (int) $data['level']);
                }
                $widths[$col] = max($widths[$col], min(45, mb_strlen(is_scalar($v) ? (string) $v : '') + 3));
            }
            if ((isset($data['level']) && $data['level'] === 0) || in_array($data['kind'] ?? null, ['group', 'result'], true)) {
                $ws->getStyle("B{$row}:{$last}{$row}")->getFont()->setBold(true);
            }
            if ($idx % 2 === 1) {
                $ws->getStyle("A{$row}:{$last}{$row}")->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('F5F6FB');
            }
        }
        $firstData = $head + 1;
        $lastData = $row;
        if ($lastData >= $firstData) {
            $ws->getStyle("A{$firstData}:{$last}{$lastData}")->getBorders()->getBottom()->setBorderStyle(Border::BORDER_THIN)->getColor()->setRGB('E5E8F0');
            $ws->getStyle("A{$firstData}:A{$lastData}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
            $ws->getStyle("A{$firstData}:A{$lastData}")->getFont()->getColor()->setRGB('94A3B8');
            foreach ($cols as $i => $c) {
                if (in_array($c['key'], ReportSummary::MAIN, true) && $c['type'] === 'money') {
                    $L = Coordinate::stringFromColumnIndex($i + 2);
                    $ws->getStyle("{$L}{$firstData}:{$L}{$lastData}")->getFont()->setBold(true);
                }
            }
        }

        // Totals row: SUBTOTAL so it follows the filter; value matches the server's totals when unfiltered.
        $totals = $meta['totals'] ?? [];
        $hasTotals = false;
        foreach ($cols as $c) {
            $hasTotals = $hasTotals || (isset($totals[$c['key']]) && is_scalar($totals[$c['key']]));
        }
        if ($hasTotals) {
            $tr = $lastData + 1;
            $ws->setCellValue("B{$tr}", 'TOTAL');
            foreach ($cols as $i => $c) {
                if ($i === 0 || ! isset($totals[$c['key']]) || ! is_scalar($totals[$c['key']])) {
                    continue;
                }
                $L = Coordinate::stringFromColumnIndex($i + 2);
                if (in_array($c['type'], ['money', 'qty', 'int'], true) && $lastData >= $firstData) {
                    $ws->setCellValue("{$L}{$tr}", "=SUBTOTAL(9,{$L}{$firstData}:{$L}{$lastData})");
                    $ws->getStyle("{$L}{$tr}")->getNumberFormat()->setFormatCode($this->format($c['type'], $c['key']));
                } else {
                    $this->put($ws, "{$L}{$tr}", $totals[$c['key']], $c['type'], $c['key']);
                }
            }
            $ts = $ws->getStyle("A{$tr}:{$last}{$tr}");
            $ts->getFont()->setBold(true)->getColor()->setRGB(self::NAVY);
            $ts->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('EEF0FF');
            $ts->getBorders()->getTop()->setBorderStyle(Border::BORDER_MEDIUM)->getColor()->setRGB(self::BLUE);
            $ts->getBorders()->getBottom()->setBorderStyle(Border::BORDER_MEDIUM)->getColor()->setRGB(self::BLUE);
            $row = $tr;
        }

        $note = $row + 2;
        $ws->setCellValueExplicit("A{$note}", 'Amounts in ₹. Totals use SUBTOTAL, so they follow the filter. Generated '.now()->format('d-m-Y H:i').' by Aristo: Billing & GST.', DataType::TYPE_STRING);
        $ws->getStyle("A{$note}")->getFont()->setItalic(true)->setSize(8)->getColor()->setRGB('94A3B8');

        // Widths, alignment, freeze, filter, print.
        $ws->getColumnDimension('A')->setWidth(5);
        foreach ($cols as $i => $c) {
            $L = Coordinate::stringFromColumnIndex($i + 2);
            $base = match ($c['type']) {
                'money' => 15, 'qty' => 11, 'int' => 9, 'date' => 11, default => 10,
            };
            $ws->getColumnDimension($L)->setWidth(max($base, min(45, $widths[$i + 2]), mb_strlen((string) $c['label']) + 3));
            if (in_array($c['type'], ['money', 'qty', 'int'], true)) {
                $ws->getStyle("{$L}{$head}:{$L}{$row}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_RIGHT)->setIndent(1);
            } elseif ($c['type'] === 'date' || $c['key'] === 'status') {
                $ws->getStyle("{$L}{$head}:{$L}{$row}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
            }
        }
        $ws->freezePane('C'.($head + 1));
        if ($lastData >= $firstData) {
            $ws->setAutoFilter("A{$head}:{$last}{$lastData}");
        }
        $ps = $ws->getPageSetup();
        $ps->setOrientation(count($cols) > 6 ? PageSetup::ORIENTATION_LANDSCAPE : PageSetup::ORIENTATION_PORTRAIT);
        $ps->setPaperSize(PageSetup::PAPERSIZE_A4);
        $ps->setFitToWidth(1)->setFitToHeight(0);
        $ps->setRowsToRepeatAtTopByStartAndEnd($head, $head);
        $ws->getHeaderFooter()->setOddFooter('&L'.self::footerText((string) $meta['title']).'&RPage &P of &N');
        $ws->setSelectedCell('A1');

        return $book;
    }

    private function put(Worksheet $ws, string $coord, mixed $v, string $type, string $key): void
    {
        if ($v === null || $v === '') {
            return;
        }
        if (in_array($type, ['money', 'qty', 'int'], true) && is_numeric($v)) {
            // Cell values only; the server's decimal strings stay the source of truth (RULES D1).
            $ws->setCellValueExplicit($coord, $type === 'int' ? (int) $v : (float) $v, DataType::TYPE_NUMERIC);
            $ws->getStyle($coord)->getNumberFormat()->setFormatCode($this->format($type, $key));
            $ws->getStyle($coord)->getAlignment()->setIndent(1);

            return;
        }
        if ($type === 'date' && is_string($v) && preg_match('/^\d{4}-\d{2}-\d{2}/', $v) === 1) {
            $ws->setCellValue($coord, ExcelDate::stringToExcel(substr($v, 0, 10)));
            $ws->getStyle($coord)->getNumberFormat()->setFormatCode('dd-mm-yyyy');
            $ws->getStyle($coord)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);

            return;
        }
        $ws->setCellValueExplicit($coord, self::safe(is_array($v) ? (string) ($v['name'] ?? '') : (string) $v), DataType::TYPE_STRING);
    }

    private function format(string $type, string $key): string
    {
        return match ($type) {
            'money' => isset($this->signed[$key]) ? self::SIGNED : self::INR,
            'qty' => self::QTY,
            default => '0',
        };
    }

    /** SECURITY §4: text that starts like a formula is stored with a leading quote. */
    private static function safe(string $s): string
    {
        return $s !== '' && in_array($s[0], ['=', '+', '-', '@'], true) ? "'".$s : $s;
    }

    private static function sheetTitle(string $title): string
    {
        $t = trim((string) preg_replace('/[\\\\\/\?\*\[\]:]/', ' ', $title));

        return mb_substr($t === '' ? 'Report' : $t, 0, 31);
    }

    private static function footerText(string $title): string
    {
        return str_replace('&', '&&', $title);
    }
}
