<?php

declare(strict_types=1);

namespace App\Domain\Import;

use App\Domain\Exceptions\DomainException;
use SimpleXMLElement;

/**
 * Reads sales vouchers from an accounting-software XML export (Tally's "Import Data" envelope,
 * the same layout our own "Export sales (XML)" writes). Returns plain arrays; matching them to
 * clients, products and numbers is SalesXmlImporter's job.
 *
 * Handles what real exports contain: UTF-16 LE/BE with or without BOM, CRLF, the chr(4) marker
 * ("&#4; Not Applicable") and other control characters that are not valid XML 1.0.
 */
final class TallyXmlReader
{
    /**
     * @return list<array{
     *   position:int, type:string, cancelled:bool, optional:bool, deleted:bool, date:?string, number:string,
     *   party:string, buyer:?string, gstin:?string, state:?string, place_of_supply:?string, address:?string, pincode:?string,
     *   narration:?string, reference:?string, file_total:?string, sales_ledger:?string,
     *   items:list<array{name:string, description:?string, qty:string, unit:?string, rate:string, discount:string, amount:string, hsn:?string, gst_rate:?string}>,
     *   ledgers:list<array{name:string, amount:string}>
     * }>
     */
    public static function vouchers(string $bytes): array
    {
        $xml = self::load($bytes);
        $out = [];
        foreach ($xml->xpath('//VOUCHER') ?: [] as $i => $v) {
            $out[] = self::voucher($v, $i + 1);
        }

        return $out;
    }

    public static function toUtf8(string $bytes): string
    {
        if (str_starts_with($bytes, "\xFF\xFE")) {
            return mb_convert_encoding(substr($bytes, 2), 'UTF-8', 'UTF-16LE');
        }
        if (str_starts_with($bytes, "\xFE\xFF")) {
            return mb_convert_encoding(substr($bytes, 2), 'UTF-8', 'UTF-16BE');
        }
        if (str_starts_with($bytes, "\xEF\xBB\xBF")) {
            return substr($bytes, 3);
        }
        // No BOM: "<\0" at the start means UTF-16 LE, "\0<" UTF-16 BE.
        $head = substr(ltrim($bytes, " \r\n\t"), 0, 2);
        if (strlen($head) === 2 && $head[1] === "\0") {
            return mb_convert_encoding($bytes, 'UTF-8', 'UTF-16LE');
        }
        if (strlen($head) === 2 && $head[0] === "\0") {
            return mb_convert_encoding($bytes, 'UTF-8', 'UTF-16BE');
        }

        return $bytes;
    }

    private static function load(string $bytes): SimpleXMLElement
    {
        $text = self::toUtf8($bytes);
        // The text is UTF-8 now whatever the declaration said; drop it so libxml does not convert again.
        $text = (string) preg_replace('/^\s*<\?xml[^>]*\?>/', '', $text);
        // Control characters (raw or as &#n;) are not allowed in XML 1.0 but Tally writes them.
        $text = (string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', $text);
        $text = (string) preg_replace_callback('/&#(x[0-9A-Fa-f]+|\d+);/', function (array $m): string {
            $n = str_starts_with($m[1], 'x') ? (int) hexdec(substr($m[1], 1)) : (int) $m[1];

            return $n < 32 && ! in_array($n, [9, 10, 13], true) ? '' : $m[0];
        }, $text);
        if (preg_match('/<!DOCTYPE|<!ENTITY/i', $text)) {
            throw self::invalid();
        }

        $previous = libxml_use_internal_errors(true);
        try {
            $xml = simplexml_load_string($text, SimpleXMLElement::class, LIBXML_NONET | LIBXML_NOCDATA | LIBXML_COMPACT);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
        if (! $xml instanceof SimpleXMLElement) {
            throw self::invalid();
        }
        if (($xml->xpath('//VOUCHER') ?: []) === []) {
            throw new DomainException('No bills were found in this file. Export sales vouchers as XML (Data Interchange) and try again.', 'VALIDATION_FAILED', ['file' => ['No vouchers in the file.']]);
        }

        return $xml;
    }

    private static function invalid(): DomainException
    {
        return new DomainException('This file could not be read as an XML export of sales bills.', 'VALIDATION_FAILED', ['file' => ['Not a valid XML export.']]);
    }

    /** @return array<string, mixed> */
    private static function voucher(SimpleXMLElement $v, int $position): array
    {
        $partyName = self::text($v, 'PARTYLEDGERNAME') ?? self::text($v, 'PARTYNAME') ?? '';

        $items = [];
        $salesLedger = null;
        foreach (['ALLINVENTORYENTRIES.LIST', 'INVENTORYENTRIES.LIST'] as $tag) {
            foreach ($v->{$tag} as $ie) {
                $name = self::text($ie, 'STOCKITEMNAME');
                if ($name === null) {
                    continue;
                }
                $desc = [];
                foreach ($ie->xpath('.//BASICUSERDESCRIPTION') ?: [] as $d) {
                    $t = self::clean((string) $d);
                    if ($t !== null) {
                        $desc[] = $t;
                    }
                }
                [$qty, $unit] = self::quantity(self::text($ie, 'BILLEDQTY') ?? self::text($ie, 'ACTUALQTY'));
                $amount = self::number(self::text($ie, 'AMOUNT')) ?? '0';
                $rate = self::number(explode('/', (string) self::text($ie, 'RATE'))[0]);
                $salesLedger ??= self::text($ie->{'ACCOUNTINGALLOCATIONS.LIST'}[0] ?? $ie, 'LEDGERNAME');
                $items[] = [
                    'name' => $name,
                    'description' => $desc === [] ? null : implode(', ', $desc),
                    'qty' => $qty ?? '0',
                    'unit' => $unit,
                    'rate' => $rate ?? '',
                    'discount' => self::number(self::text($ie, 'DISCOUNT')) ?? '0',
                    'amount' => ltrim($amount, '-'),
                    'hsn' => self::digits(self::text($ie, 'GSTHSNNAME') ?? self::text($ie, 'HSNCODE')),
                    'gst_rate' => self::gstRate($ie),
                ];
            }
        }

        $ledgers = [];
        $fileTotal = null;
        foreach (['LEDGERENTRIES.LIST', 'ALLLEDGERENTRIES.LIST'] as $tag) {
            foreach ($v->{$tag} as $le) {
                $name = self::text($le, 'LEDGERNAME');
                if ($name === null) {
                    continue;
                }
                $amount = self::number(self::text($le, 'AMOUNT')) ?? '0';
                $isParty = self::text($le, 'ISPARTYLEDGER') === 'Yes' || mb_strtolower($name) === mb_strtolower($partyName);
                if ($isParty && $fileTotal === null) {
                    $fileTotal = ltrim($amount, '-');

                    continue;
                }
                $ledgers[] = ['name' => $name, 'amount' => $amount];
            }
        }

        $address = [];
        foreach ($v->xpath('./ADDRESS.LIST/ADDRESS | ./BASICBUYERADDRESS.LIST/BASICBUYERADDRESS') ?: [] as $a) {
            $t = self::clean((string) $a);
            if ($t !== null && ! in_array($t, $address, true)) {
                $address[] = $t;
            }
        }
        $date = self::text($v, 'DATE');

        return [
            'position' => $position,
            'type' => (string) ($v['VCHTYPE'] ?? '') !== '' ? (string) $v['VCHTYPE'] : (self::text($v, 'VOUCHERTYPENAME') ?? ''),
            'cancelled' => self::text($v, 'ISCANCELLED') === 'Yes',
            'optional' => self::text($v, 'ISOPTIONAL') === 'Yes',
            'deleted' => self::text($v, 'ISDELETED') === 'Yes' || strcasecmp((string) ($v['ACTION'] ?? ''), 'Delete') === 0,
            'date' => $date !== null && preg_match('/^(\d{4})(\d{2})(\d{2})$/', $date, $m) ? "{$m[1]}-{$m[2]}-{$m[3]}" : null,
            'number' => self::text($v, 'VOUCHERNUMBER') ?? '',
            'party' => $partyName,
            // The buyer's own name on a cash bill (party ledger "Cash", buyer "Prince Sharma").
            'buyer' => self::text($v, 'PARTYMAILINGNAME') ?? self::text($v, 'BASICBUYERNAME'),
            'gstin' => self::text($v, 'PARTYGSTIN'),
            'state' => self::text($v, 'STATENAME'),
            'place_of_supply' => self::text($v, 'PLACEOFSUPPLY'),
            'address' => $address === [] ? null : mb_substr(implode(', ', $address), 0, 500),
            'pincode' => self::digits(self::text($v, 'PARTYPINCODE')),
            'narration' => self::text($v, 'NARRATION'),
            'reference' => self::text($v, 'REFERENCE'),
            'file_total' => $fileTotal,
            'sales_ledger' => $salesLedger,
            'items' => $items,
            'ledgers' => $ledgers,
        ];
    }

    private static function text(SimpleXMLElement $el, string $tag): ?string
    {
        return isset($el->{$tag}) ? self::clean((string) $el->{$tag}) : null;
    }

    private static function clean(string $v): ?string
    {
        $v = trim((string) preg_replace('/[\s\x{00A0}]+/u', ' ', $v));

        return $v === '' ? null : $v;
    }

    /** "1,250.50" / "₹7.00" / "-32643.00" → "1250.50"; null when there is no number. */
    private static function number(?string $v): ?string
    {
        if ($v === null) {
            return null;
        }
        $v = str_replace(',', '', $v);

        return preg_match('/-?\d+(?:\.\d+)?/', $v, $m) ? $m[0] : null;
    }

    private static function digits(?string $v): ?string
    {
        $d = $v === null ? '' : (string) preg_replace('/\D/', '', $v);

        return $d === '' ? null : $d;
    }

    /** " 410 Nos" → ["410", "Nos"]; "2 Box = 24 Pcs" → ["2", "Box"]. @return array{0:?string, 1:?string} */
    private static function quantity(?string $v): array
    {
        if ($v === null || ! preg_match('/(-?[\d,]+(?:\.\d+)?)\s*([^\s=\d][^\s=]*)?/u', $v, $m)) {
            return [null, null];
        }

        return [ltrim(str_replace(',', '', $m[1]), '-'), $m[2] ?? null];
    }

    /** The integrated (IGST) rate on the line, which is the item's full GST rate. */
    private static function gstRate(SimpleXMLElement $ie): ?string
    {
        foreach ($ie->xpath('.//RATEDETAILS.LIST') ?: [] as $r) {
            $head = mb_strtolower((string) $r->GSTRATEDUTYHEAD);
            if (in_array($head, ['igst', 'integrated tax'], true)) {
                return self::number((string) $r->GSTRATE);
            }
        }
        $rate = self::number(isset($ie->GSTRATE) ? (string) $ie->GSTRATE : null);

        return $rate;
    }
}
