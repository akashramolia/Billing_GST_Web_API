<?php

declare(strict_types=1);

namespace App\Domain\BankStatements;

use App\Domain\Exceptions\DomainException;
use PrinsFrank\PdfParser\Document\ContentStream\PositionedText\PositionedTextElement;
use PrinsFrank\PdfParser\Exception\AuthenticationFailedException;
use PrinsFrank\PdfParser\PdfParser;
use SensitiveParameter;
use Throwable;

/**
 * The words of a PDF with their place on the page. Place and size are floats: they are never money.
 *
 * @phpstan-type Word array{t: string, x: float, r: float}
 * @phpstan-type Row array{y: float, h: float, words: list<Word>}
 */
final class StatementPdf
{
    /** @param list<list<Row>> $pages rows of each page, top to bottom */
    private function __construct(
        public readonly array $pages,
        /** The password that opened the file; null when it needed none. */
        #[SensitiveParameter] public readonly ?string $password,
    ) {}

    /**
     * Null when the file has a password and none of the given ones opens it.
     *
     * @param  iterable<string>  $passwords
     */
    public static function open(string $content, #[SensitiveParameter] iterable $passwords): ?self
    {
        $used = null;
        $security = new TryPasswords($passwords, function (string $password) use (&$used): void {
            $used = $password;
        });
        try {
            $document = (new PdfParser)->parseString($content, false, $security);
            $pages = [];
            foreach ($document->getPages() as $page) {
                $pages[] = self::rows($page->getPositionedTextElements());
            }
        } catch (AuthenticationFailedException) {
            return null;
        } catch (Throwable $e) {
            // The message of the parser can hold parts of the file, so only its kind is logged.
            logger()->warning('Bank statement PDF could not be read', ['error' => $e::class]);

            throw new DomainException('This PDF could not be read. Download the statement from your bank again and retry.', 'STATEMENT_UNREADABLE');
        }

        return new self($pages, $used);
    }

    /** Text of the first page, one line per row. */
    public function firstPage(): string
    {
        return implode("\n", array_map(self::text(...), $this->pages[0] ?? []));
    }

    public function hasText(): bool
    {
        return array_filter($this->pages) !== [];
    }

    /** @param Row $row */
    public static function text(array $row): string
    {
        return implode(' ', array_column($row['words'], 't'));
    }

    /**
     * @param  list<PositionedTextElement>  $elements
     * @return list<Row>
     */
    private static function rows(array $elements): array
    {
        $pieces = [];
        $before = null; // matrix, text and end of the piece drawn before
        foreach ($elements as $e) {
            $text = $e->getText();
            $m = $e->absoluteMatrix;
            $sideways = abs($m->scaleX) < 0.001 && abs($m->shearX) > 0.001;
            $x = $sideways ? $m->offsetY * ($m->shearX > 0 ? 1 : -1) : $m->offsetX;
            $y = $sideways ? -$m->offsetX * ($m->shearX > 0 ? 1 : -1) : $m->offsetY;
            $size = abs($e->textState->getFontSize() * ($sideways ? $m->shearX : $m->scaleY)) ?: 8.0;
            $width = 0.0;
            if (! $sideways) {
                try {
                    $width = $e->getAdvanceWidth();
                } catch (Throwable) {
                    // A font without widths: estimated below.
                }
            }
            if ($width <= 0 && $text !== '') {
                $width = mb_strlen($text) * $size * 0.5;
            }
            // Some programs (Crystal Reports) draw a line in pieces without giving each its place: the parser then puts
            // all of them where the first one starts. The same text twice in one place is a bold look, not a next piece.
            if ($before !== null && $before[0] == $m) {
                $x = $before[1] === $text ? $before[2] : $before[3];
            }
            $before = [$m, $text, $x, $x + $width];
            array_push($pieces, ...self::split($text, $x, $width, $y, $size));
        }
        usort($pieces, fn (array $a, array $b): int => $b['y'] <=> $a['y']);

        $rows = [];
        foreach ($pieces as $p) {
            $last = array_key_last($rows);
            if ($last !== null && $rows[$last]['y'] - $p['y'] <= 0.35 * min($rows[$last]['h'], $p['h'])) {
                $rows[$last]['words'][] = $p;
            } else {
                $rows[] = ['y' => $p['y'], 'h' => $p['h'], 'words' => [$p]];
            }
        }

        return array_map(fn (array $row): array => ['y' => $row['y'], 'h' => $row['h'], 'words' => self::join($row['words'])], $rows);
    }

    /**
     * One element can hold a whole line; its words are placed by their share of the width.
     *
     * @return list<array{t: string, x: float, r: float, y: float, h: float}>
     */
    private static function split(string $text, float $x, float $width, float $y, float $h): array
    {
        $length = max(1, mb_strlen($text));
        preg_match_all('/\S+/u', $text, $m, PREG_OFFSET_CAPTURE);
        $out = [];
        foreach ($m[0] as [$word, $offset]) {
            $start = mb_strlen(substr($text, 0, $offset));
            $out[] = ['t' => $word, 'x' => $x + $width * $start / $length, 'r' => $x + $width * ($start + mb_strlen($word)) / $length, 'y' => $y, 'h' => $h];
        }

        return $out;
    }

    /**
     * Left to right; pieces that touch (a word drawn letter by letter) become one word.
     *
     * @param  list<array{t: string, x: float, r: float, y: float, h: float}>  $pieces
     * @return list<Word>
     */
    private static function join(array $pieces): array
    {
        usort($pieces, fn (array $a, array $b): int => $a['x'] <=> $b['x']);
        $words = [];
        foreach ($pieces as $p) {
            $last = array_key_last($words);
            if ($last !== null) {
                $gap = $p['x'] - $words[$last]['r'];
                if ($p['t'] === $words[$last]['t'] && abs($p['x'] - $words[$last]['x']) < 0.1 * $p['h']) {
                    continue; // drawn twice to look bold
                }
                if (abs($gap) < 0.12 * $p['h']) {
                    $words[$last]['t'] .= $p['t'];
                    $words[$last]['r'] = $p['r'];

                    continue;
                }
            }
            $words[] = ['t' => $p['t'], 'x' => $p['x'], 'r' => $p['r']];
        }

        return $words;
    }
}
