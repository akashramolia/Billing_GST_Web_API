<?php

declare(strict_types=1);

namespace App\Pdf;

use Barryvdh\DomPDF\Facade\Pdf;
use Barryvdh\DomPDF\PDF as LaravelPdf;
use Dompdf\Canvas;
use Dompdf\Dompdf;
use Dompdf\FontMetrics;
use Dompdf\Frame;

/**
 * Renders a printed document whose header and footer stay fixed on every page (T-214).
 *
 * The view gets `$frame` with:
 *  - `footer`      points reserved at the bottom of every page for the element #pdf-footer (position: fixed)
 *  - `filler`      points of blank item rows to add before the closing block #pdf-end, so on the last page
 *                  the totals sit right on top of the footer and the item columns reach down to them
 *  - `footer_only` true for the measuring pass: render nothing but the footer, in normal flow
 *
 * The header is the view's own job: put it in the item table's <thead>, which dompdf repeats on every page.
 * Every page also gets "Page X of Y" and, on all but the last page, "Continued on next page", written on the
 * footer's last line (keep that line free on the right and in the middle).
 */
final class FixedPagePdf
{
    /** Extra space between the item area and the footer, in points. */
    private const GAP = 0.0;

    /** @param array<string, mixed> $data */
    public static function render(string $view, array $data, string $paper, string $orientation = 'portrait'): LaravelPdf
    {
        // 1. How tall is the footer? Render it alone, with the same page width.
        $measure = self::make($view, $data, ['footer' => 0.0, 'filler' => 0.0, 'footer_only' => true], $paper, $orientation);
        $footer = self::$seen['pdf-footer'] ?? null;
        $footerH = $footer ? ceil($footer['h']) : 0.0;

        // 2. Lay out the page with that much room kept for the footer and see how much space the last page has left.
        $frame = ['footer' => $footerH, 'filler' => 0.0, 'footer_only' => false];
        $pdf = self::make($view, $data, $frame, $paper, $orientation);
        $gap = self::lastPageGap($pdf);
        $pages = $pdf->getDomPDF()->getCanvas()->get_page_count();

        // 3. Fill that space with empty item rows so the totals sit on the footer, as on a printed form.
        //    Never let the filler push the totals onto a new page: try a little less, then give up on it.
        if ($gap !== null && $gap > 4) {
            $best = null;
            foreach ([$gap - 0.3, $gap - 3, $gap - 8] as $filler) {
                $try = self::make($view, $data, ['filler' => $filler] + $frame, $paper, $orientation);
                $after = self::lastPageGap($try);
                if ($after !== null && $after >= 0 && $try->getDomPDF()->getCanvas()->get_page_count() === $pages) {
                    $best = $try;
                    break;
                }
            }
            if ($best !== null) {
                $pdf = $best;
            } else {
                $pdf = self::make($view, $data, $frame, $paper, $orientation);
            }
        }

        self::pageLine($pdf->getDomPDF(), $footerH, self::$seen['content'] ?? null);

        return $pdf;
    }

    /** Boxes of #pdf-footer and #pdf-end and the page content area, noted while dompdf draws the last render. */
    private static array $seen = [];

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $frame
     */
    private static function make(string $view, array $data, array $frame, string $paper, string $orientation): LaravelPdf
    {
        $pdf = Pdf::loadView($view, $data + ['frame' => $frame])->setPaper($paper, $orientation);
        self::$seen = [];
        $pdf->getDomPDF()->setCallbacks([['event' => 'end_frame', 'f' => function (Frame $f, Canvas $canvas): void {
            $node = $f->get_node();
            if (! $node instanceof \DOMElement) {
                return;
            }
            if ($node->nodeName === 'td' || $node->nodeName === 'th') {
                self::noteItemCell($f, $canvas->get_page_number());

                return;
            }
            $id = $node->getAttribute('id');
            if ($id === 'pdf-footer' || $id === 'pdf-end') {
                $b = $f->get_border_box();
                self::$seen[$id] = ['y' => (float) $b['y'], 'h' => (float) $f->get_margin_height(), 'page' => $canvas->get_page_number()];
            }
        }]]);
        $pdf->render();
        $pdf->getDomPDF()->setCallbacks([]);
        self::$seen['content'] = self::contentBox($pdf->getDomPDF());

        return $pdf;
    }

    /**
     * Remembers the column borders of the last item row drawn on each page, so pageLine() can carry them down to
     * the footer: a page that ends early (the next row did not fit) keeps a closed box, like a printed form.
     */
    private static function noteItemCell(Frame $td, int $page): void
    {
        $tr = $td->get_parent();
        $group = $tr?->get_parent();
        $table = $group?->get_parent();
        $tableNode = $table?->get_node();
        if (! $tableNode instanceof \DOMElement || $tableNode->getAttribute('id') !== 'pdf-items' || $group->get_node()->nodeName === 'thead') {
            return;
        }
        $b = $td->get_border_box();
        $bottom = (float) $b['y'] + (float) $b['h'];
        $row = self::$seen['rows'][$page] ?? null;
        if ($row === null || $row['tr'] !== $tr->get_id()) {
            if ($row !== null && $bottom < $row['bottom'] - 0.1) {
                return;
            }
            $row = ['tr' => $tr->get_id(), 'bottom' => $bottom, 'lines' => []];
        }
        $st = $td->get_style();
        if ((float) $st->border_left_width > 0 && $st->border_left_style !== 'none') {
            $row['lines'][] = [(float) $b['x'], (float) $st->border_left_width, $st->border_left_color];
        }
        if ((float) $st->border_right_width > 0 && $st->border_right_style !== 'none') {
            $row['lines'][] = [(float) $b['x'] + (float) $b['w'], (float) $st->border_right_width, $st->border_right_color];
        }
        $row['bottom'] = max($row['bottom'], $bottom);
        self::$seen['rows'][$page] = $row;
    }

    /** @return array{x: float, y: float, w: float, h: float} The page area inside the @page margins, in points. */
    private static function contentBox(Dompdf $dompdf): array
    {
        $canvas = $dompdf->getCanvas();
        $w = (float) $canvas->get_width();
        $h = (float) $canvas->get_height();
        $style = $dompdf->getTree()->get_root()->get_style();
        $pt = fn ($v) => (float) $style->length_in_pt($v, $w);
        [$top, $right, $bottom, $left] = [$pt($style->margin_top), $pt($style->margin_right), $pt($style->margin_bottom), $pt($style->margin_left)];

        return ['x' => $left, 'y' => $top, 'w' => $w - $left - $right, 'h' => $h - $top - $bottom];
    }

    /** Space left under #pdf-end on the last page, in points (null when the view has no #pdf-end). */
    private static function lastPageGap(LaravelPdf $pdf): ?float
    {
        $end = self::$seen['pdf-end'] ?? null;
        $content = self::$seen['content'] ?? null;
        if ($end === null || $content === null) {
            return null;
        }

        return $content['y'] + $content['h'] - ($end['y'] + $end['h']) - self::GAP;
    }

    /** "Continued on next page" (all but the last page) and "Page X of Y" on the footer's last line. */
    /** @param  array{x: float, y: float, w: float, h: float}|null  $cb */
    private static function pageLine(Dompdf $dompdf, float $footerH, ?array $cb): void
    {
        if ($cb === null) {
            return;
        }
        $canvas = $dompdf->getCanvas();
        $metrics = $dompdf->getFontMetrics();
        $font = $metrics->getFont('DejaVu Sans');
        $left = (float) $cb['x'];
        $right = $left + (float) $cb['w'];
        // Baseline of the footer's last line: the bottom of the footer box, less a little.
        $y = (float) $cb['y'] + (float) $cb['h'] + $footerH - 9.5;
        $size = 7.0;

        $rows = self::$seen['rows'] ?? [];
        $footerTop = (float) $cb['y'] + (float) $cb['h'];
        $canvas->page_script(function (int $page, int $count, Canvas $c, FontMetrics $fm) use ($font, $right, $left, $y, $size, $rows, $footerTop): void {
            $row = $rows[$page] ?? null;
            if ($page < $count && $row !== null && $row['bottom'] < $footerTop - 0.5) {
                $rgb = fn ($col) => is_array($col) ? [(float) ($col[0] ?? 0), (float) ($col[1] ?? 0), (float) ($col[2] ?? 0)] : [0, 0, 0];
                foreach ($row['lines'] as [$lx, $lw, $lc]) {
                    $c->line($lx, $row['bottom'], $lx, $footerTop + 0.5, $rgb($lc), $lw);
                }
            }
            $text = 'Page '.$page.' of '.$count;
            $c->text($right - $fm->getTextWidth($text, $font, $size) - 2, $y, $text, $font, $size, [0, 0, 0]);
            if ($page < $count) {
                $more = 'Continued on next page…';
                $c->text(($left + $right - $fm->getTextWidth($more, $font, $size)) / 2, $y, $more, $font, $size, [0, 0, 0]);
            }
        });
    }
}
