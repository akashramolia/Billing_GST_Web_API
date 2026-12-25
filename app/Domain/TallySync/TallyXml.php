<?php

declare(strict_types=1);

namespace App\Domain\TallySync;

use App\Domain\Exceptions\DomainException;
use App\Models\State;
use DOMElement;
use Generator;
use SimpleXMLElement;
use XMLReader;

/**
 * Reading what Tally sends back: one element at a time (a month of vouchers can be tens of MB), and Tally's
 * way of writing amounts ("-1,180.00", "-$ 100.00 @ ₹ 82.00/$ = -₹ 8200.00"), quantities ("10 Nos") and dates.
 */
final class TallyXml
{
    /** Largest answer accepted, unpacked. */
    public const MAX_BYTES = 400 * 1024 * 1024;

    /**
     * Unpacks an uploaded answer, drops characters XML 1.0 does not allow (Tally writes "&#4;") and stores it packed.
     *
     * @param  resource  $in  gzip data
     */
    public static function store($in, string $path): int
    {
        $out = gzopen($path, 'wb6');
        if ($out === false) {
            throw new \RuntimeException('Cannot write '.$path);
        }
        $inflate = inflate_init(ZLIB_ENCODING_GZIP);
        $size = 0;
        $tail = '';
        try {
            while (! feof($in)) {
                $chunk = fread($in, 65536);
                if ($chunk === false || $chunk === '') {
                    break;
                }
                $text = @inflate_add($inflate, $chunk);
                if ($text === false) {
                    throw new DomainException('The answer could not be unpacked.', 'VALIDATION_FAILED');
                }
                $size += strlen($text);
                if ($size > self::MAX_BYTES) {
                    throw new DomainException('The answer from Tally is too large.', 'VALIDATION_FAILED');
                }
                // Hold back the end, so a "&#4;" split over two chunks is still seen whole.
                $text = $tail.$text;
                $tail = substr($text, -12);
                gzwrite($out, self::clean(substr($text, 0, -12)));
                $tail = strlen($text) <= 12 ? $text : $tail;
            }
            gzwrite($out, self::clean($tail));
        } finally {
            gzclose($out);
        }

        return $size;
    }

    public static function clean(string $utf8): string
    {
        $utf8 = (string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', $utf8);

        return (string) preg_replace_callback('/&#(x[0-9A-Fa-f]{1,6}|\d{1,7});/', function (array $m): string {
            $n = str_starts_with($m[1], 'x') ? (int) hexdec(substr($m[1], 1)) : (int) $m[1];
            $ok = in_array($n, [9, 10, 13], true) || ($n >= 0x20 && $n <= 0xD7FF) || ($n >= 0xE000 && $n <= 0xFFFD) || ($n >= 0x10000 && $n <= 0x10FFFF);

            return $ok ? $m[0] : '';
        }, $utf8);
    }

    /**
     * Every element with one of these names, in file order.
     *
     * @param  list<string>  $tags
     * @return Generator<int, SimpleXMLElement>
     */
    public static function each(string $path, array $tags): Generator
    {
        $previous = libxml_use_internal_errors(true);
        $reader = new XMLReader;
        try {
            if (! @$reader->open('compress.zlib://'.$path, null, LIBXML_NONET | LIBXML_COMPACT)) {
                throw self::unreadable();
            }
            $more = @$reader->read();
            while ($more) {
                if ($reader->nodeType === XMLReader::DOC_TYPE) {
                    throw self::unreadable();
                }
                if ($reader->nodeType === XMLReader::ELEMENT && in_array($reader->name, $tags, true)) {
                    $node = @$reader->expand();
                    if (! $node instanceof DOMElement) {
                        throw self::unreadable();
                    }
                    $doc = new \DOMDocument;
                    $copy = $doc->importNode($node, true);
                    $doc->appendChild($copy);
                    $element = simplexml_import_dom($doc);
                    if ($element instanceof SimpleXMLElement) {
                        yield $element;
                    }
                    $more = @$reader->next();

                    continue;
                }
                $more = @$reader->read();
            }
            foreach (libxml_get_errors() as $error) {
                if ($error->level === LIBXML_ERR_FATAL) {
                    throw self::unreadable();
                }
            }
        } finally {
            $reader->close();
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }

    private static function unreadable(): DomainException
    {
        return new DomainException('The answer from Tally could not be read.', 'VALIDATION_FAILED');
    }

    /** Text of a direct child, null when missing or empty. */
    public static function text(SimpleXMLElement $el, string $tag): ?string
    {
        return isset($el->{$tag}) ? self::tidy((string) $el->{$tag}) : null;
    }

    /** First non-empty of several child names. */
    public static function first(SimpleXMLElement $el, string ...$tags): ?string
    {
        foreach ($tags as $tag) {
            $v = self::text($el, $tag);
            if ($v !== null) {
                return $v;
            }
        }

        return null;
    }

    public static function yes(SimpleXMLElement $el, string $tag): bool
    {
        return strcasecmp((string) self::text($el, $tag), 'Yes') === 0;
    }

    public static function int(SimpleXMLElement $el, string $tag): int
    {
        return (int) preg_replace('/\D/', '', (string) self::text($el, $tag));
    }

    /** Address lines and other repeated values joined into one line. */
    public static function lines(SimpleXMLElement $el, string $xpath, string $glue = ', '): ?string
    {
        $out = [];
        foreach ($el->xpath($xpath) ?: [] as $line) {
            $t = self::tidy((string) $line);
            if ($t !== null && ! in_array($t, $out, true)) {
                $out[] = $t;
            }
        }

        return $out === [] ? null : implode($glue, $out);
    }

    public static function tidy(string $v): ?string
    {
        $v = trim((string) preg_replace('/[\s\x{00A0}]+/u', ' ', $v));

        return $v === '' ? null : $v;
    }

    /** "-1,180.00", "(-)₹ 5", "-$ 100 @ ₹ 82/$ = -₹ 8,200" → a plain number in rupees, null when there is none. */
    public static function amount(?string $v): ?string
    {
        if ($v === null) {
            return null;
        }
        if (str_contains($v, '=')) {
            $v = substr($v, (int) strrpos($v, '=') + 1);
        }
        $v = str_replace([',', ' '], '', $v);
        if (! preg_match('/\d+(?:\.\d+)?/', $v, $m)) {
            return null;
        }
        // The sign can sit before the currency sign, or be written "(-)".
        $negative = str_contains((string) strstr($v, $m[0], true), '-');

        return ($negative ? '-' : '').$m[0];
    }

    /** "50.00/Nos" → "50.00". */
    public static function rate(?string $v): ?string
    {
        return $v === null ? null : self::amount(explode('/', $v)[0]);
    }

    /** " 410 Nos" → [["410", "Nos"]]; "2 Box = 24 Pcs" → [["2", "Box"], ["24", "Pcs"]]. @return list<array{0: string, 1: ?string}> */
    public static function quantities(?string $v): array
    {
        $out = [];
        foreach (explode('=', str_replace(['(', ')'], ['=', ''], (string) $v)) as $part) {
            if (preg_match('/^\s*(-?[\d,]+(?:\.\d+)?)\s*(\D.*)?$/u', $part, $m)) {
                $out[] = [ltrim(str_replace(',', '', $m[1]), '-'), self::tidy($m[2] ?? '')];
            }
        }

        return $out;
    }

    /** "20260401" or "1-Apr-2026" → "2026-04-01". */
    public static function date(?string $v): ?string
    {
        if ($v === null) {
            return null;
        }
        if (preg_match('/^(\d{4})(\d{2})(\d{2})$/', $v, $m)) {
            return checkdate((int) $m[2], (int) $m[3], (int) $m[1]) ? "{$m[1]}-{$m[2]}-{$m[3]}" : null;
        }
        if (preg_match('/^(\d{1,2})-([A-Za-z]{3})-(\d{2}|\d{4})$/', $v, $m)) {
            $year = strlen($m[3]) === 2 ? '20'.$m[3] : $m[3];
            $d = \DateTimeImmutable::createFromFormat('!j-M-Y', "{$m[1]}-{$m[2]}-{$year}");

            return $d === false ? null : $d->format('Y-m-d');
        }

        return null;
    }

    public static function digits(?string $v): ?string
    {
        $d = $v === null ? '' : (string) preg_replace('/\D/', '', $v);

        return $d === '' ? null : $d;
    }

    /** Names are the same in Tally whatever the case and spacing. */
    public static function key(string $name): string
    {
        return mb_strtolower((string) preg_replace('/[\s\x{00A0}]+/u', '', $name));
    }

    public static function state(?string $name): ?State
    {
        if ($name === null || trim($name) === '') {
            return null;
        }
        static $byKey = null;
        if ($byKey === null || app()->runningUnitTests()) {
            $byKey = [];
            foreach (State::query()->get() as $s) {
                $byKey[self::stateKey($s->name)] = $s;
            }
        }

        return $byKey[self::stateKey($name)] ?? null;
    }

    private static function stateKey(string $name): string
    {
        return self::key(str_replace('&', 'and', $name));
    }
}
