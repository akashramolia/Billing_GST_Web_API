<?php

declare(strict_types=1);

namespace App\Exports;

use App\Domain\Reports\FinalStatement;
use App\Domain\Reports\StatementLayout;
use App\Models\Company;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Worksheet\PageSetup;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/**
 * XLSX of a Tally / Miracle P&L or Balance Sheet (T-140): same two sides and lines as the PDF.
 * Tally side = Particulars | inner | outer (| %); Miracle side = Amount (| %) | Particulars.
 */
final class StatementSpreadsheet
{
    /** Signed Indian format: negatives print as (-) like the PDF. */
    private const FMT = '[>=10000000]##\,##\,##\,##0.00;[>=100000]##\,##\,##0.00;##,##0.00';

    private const NEG = '#,##,##0.00;"(-)"#,##,##0.00';

    /** @param array<string, mixed> $meta */
    public function build(Company $company, array $meta): Spreadsheet
    {
        $st = $meta['statement'];
        $miracle = $st['format'] === 'miracle';
        $pct = (bool) ($st['options']['percent'] ?? false);
        $vertical = ($st['options']['layout'] ?? 'horizontal') === 'vertical';
        $w = ($miracle ? 2 : 3) + ($pct ? 1 : 0);
        $n = $vertical ? $w : 2 * $w;
        $last = Coordinate::stringFromColumnIndex($n);

        $book = new Spreadsheet;
        $book->getProperties()->setCreator('Aristo: Billing & GST')->setTitle((string) $meta['title']);
        $book->getDefaultStyle()->getFont()->setName('Calibri')->setSize(10);
        $ws = $book->getActiveSheet();
        $ws->setTitle($st['kind'] === 'pl' ? 'Profit & Loss' : 'Balance Sheet');
        $ws->setShowGridlines(false);

        $title = $st['kind'] === 'pl' ? ($miracle ? 'Profit & Loss Account' : 'Profit & Loss A/c') : 'Balance Sheet';
        $period = $st['kind'] === 'pl' ? $st['amount_label'] : FinalStatement::periodLabel((string) $meta['filters']['from'], (string) $meta['filters']['to'], $st['format']);
        $head = [
            [$company->name, 14, true],
            [ReportExporter::address($company).($company->gstin ? '  ·  GSTIN '.$company->gstin : ''), 9, false],
            [$title, 12, true],
            [$period.($st['scale_label'] ? '  ·  '.$st['scale_label'] : ''), 10, false],
        ];
        $r = 0;
        foreach ($head as [$text, $size, $bold]) {
            $r++;
            $ws->mergeCells("A{$r}:{$last}{$r}");
            $ws->setCellValueExplicit("A{$r}", self::safe((string) $text), DataType::TYPE_STRING);
            $ws->getStyle("A{$r}")->getFont()->setSize($size)->setBold($bold);
            $ws->getStyle("A{$r}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        }

        // Column header.
        $r += 2;
        $hdr = $r;
        $titles = $vertical ? ['Particulars'] : [$st['left_title'], $st['right_title']];
        foreach ($titles as $i => $t) {
            $c = 1 + $i * $w;
            $cells = $miracle ? ['Amount', ...($pct ? ['%'] : []), $t] : [$t, '', $st['amount_label'], ...($pct ? ['%'] : [])];
            foreach ($cells as $j => $v) {
                $ws->setCellValueExplicit(Coordinate::stringFromColumnIndex($c + $j).$r, self::safe((string) $v), DataType::TYPE_STRING);
            }
        }
        $hs = $ws->getStyle("A{$r}:{$last}{$r}");
        $hs->getFont()->setBold(true);
        $hs->getBorders()->getTop()->setBorderStyle(Border::BORDER_THIN);
        $hs->getBorders()->getBottom()->setBorderStyle(Border::BORDER_THIN);

        foreach (StatementLayout::sections($st) as $s) {
            if ($s['title']) {
                $r++;
                $ws->setCellValueExplicit("A{$r}", self::safe($s['title']), DataType::TYPE_STRING);
                $ws->getStyle("A{$r}")->getFont()->setBold(true)->setUnderline(true);
            }
            foreach ($s['rows'] as $pair) {
                $r++;
                foreach ($pair as $i => $cell) {
                    if ($cell !== null) {
                        $this->put($ws, 1 + $i * $w, $r, $cell, $miracle, $pct);
                    }
                }
            }
            if (! $vertical) {
                $r++;
                foreach ($s['totals'] as $i => $t) {
                    $c = 1 + $i * $w;
                    if (! $miracle) {
                        $ws->setCellValue(Coordinate::stringFromColumnIndex($c).$r, 'Total');
                    }
                    $this->num($ws, Coordinate::stringFromColumnIndex($miracle ? $c : $c + 2).$r, $t);
                }
                $ts = $ws->getStyle("A{$r}:{$last}{$r}");
                $ts->getFont()->setBold(true);
                $ts->getBorders()->getTop()->setBorderStyle(Border::BORDER_THIN);
                $ts->getBorders()->getBottom()->setBorderStyle(Border::BORDER_DOUBLE);
            }
        }
        if (! $vertical) {
            $mid = Coordinate::stringFromColumnIndex($w + 1);
            $ws->getStyle("{$mid}{$hdr}:{$mid}{$r}")->getBorders()->getLeft()->setBorderStyle(Border::BORDER_THIN);
        }

        foreach ($vertical ? [0] : [0, 1] as $i) {
            $c = 1 + $i * $w;
            $widths = $miracle ? [15, ...($pct ? [8] : []), 42] : [40, 15, 15, ...($pct ? [8] : [])];
            foreach ($widths as $j => $width) {
                $ws->getColumnDimension(Coordinate::stringFromColumnIndex($c + $j))->setWidth($width);
            }
        }
        $ps = $ws->getPageSetup();
        $ps->setOrientation($vertical ? PageSetup::ORIENTATION_PORTRAIT : PageSetup::ORIENTATION_LANDSCAPE);
        $ps->setPaperSize(PageSetup::PAPERSIZE_A4);
        $ps->setFitToWidth(1)->setFitToHeight(0);
        $ps->setRowsToRepeatAtTopByStartAndEnd($hdr, $hdr);
        $ws->freezePane('A'.($hdr + 1));
        $ws->setSelectedCell('A1');

        return $book;
    }

    /** @param array<string, mixed> $cell */
    private function put(Worksheet $ws, int $c, int $r, array $cell, bool $miracle, bool $pct): void
    {
        $style = $cell['style'] ?? 'line';
        $textCol = $miracle ? $c + 1 + ($pct ? 1 : 0) : $c;
        $coord = Coordinate::stringFromColumnIndex($textCol).$r;
        $ws->setCellValueExplicit($coord, self::safe((string) ($cell['text'] ?? '')), DataType::TYPE_STRING);
        $ws->getStyle($coord)->getAlignment()->setIndent(2 * (int) ($cell['indent'] ?? 0));
        $bold = in_array($style, ['head', 'result', 'side', 'subtotal'], true);
        $ws->getStyle($coord)->getFont()->setBold($bold)->setItalic(in_array($style, ['sub', 'total'], true));
        if ($miracle) {
            $a = Coordinate::stringFromColumnIndex($c).$r;
            $this->num($ws, $a, $cell['inner'] ?? null);
            if ($style === 'total' || $bold) {
                $ws->getStyle($a)->getFont()->setBold(true);
            }
            if ($style === 'total') {
                $ws->getStyle($a)->getBorders()->getTop()->setBorderStyle(Border::BORDER_THIN);
            }
            if ($pct && isset($cell['pct'])) {
                $this->pct($ws, Coordinate::stringFromColumnIndex($c + 1).$r, $cell['pct']);
            }

            return;
        }
        $this->num($ws, Coordinate::stringFromColumnIndex($c + 1).$r, $cell['inner'] ?? null);
        $outer = Coordinate::stringFromColumnIndex($c + 2).$r;
        $this->num($ws, $outer, $cell['outer'] ?? null);
        $ws->getStyle($outer)->getFont()->setBold($bold);
        if ($pct && isset($cell['pct'])) {
            $this->pct($ws, Coordinate::stringFromColumnIndex($c + 3).$r, $cell['pct']);
        }
    }

    private function num(Worksheet $ws, string $coord, ?string $v): void
    {
        if ($v === null || ! is_numeric($v) || (float) $v === 0.0) {
            return;
        }
        $ws->setCellValueExplicit($coord, (float) $v, DataType::TYPE_NUMERIC);
        $ws->getStyle($coord)->getNumberFormat()->setFormatCode(str_starts_with($v, '-') ? self::NEG : self::FMT);
        $ws->getStyle($coord)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_RIGHT);
    }

    private function pct(Worksheet $ws, string $coord, string $v): void
    {
        $ws->setCellValueExplicit($coord, (float) $v / 100, DataType::TYPE_NUMERIC);
        $ws->getStyle($coord)->getNumberFormat()->setFormatCode('0.00%');
    }

    /** SECURITY §4: text that starts like a formula is stored with a leading quote. */
    private static function safe(string $s): string
    {
        return $s !== '' && in_array($s[0], ['=', '+', '-', '@'], true) ? "'".$s : $s;
    }
}
