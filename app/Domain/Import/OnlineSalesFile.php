<?php

declare(strict_types=1);

namespace App\Domain\Import;

use App\Domain\Exceptions\DomainException;
use App\Support\Money;
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\Reader\Xlsx;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use Throwable;

/**
 * Reads the Excel files of the marketplaces (module 31): Meesho's tcs_sales and tcs_sales_return, Flipkart's sales report.
 * Columns are found by their heading, so their order and any extra columns do not matter. Buyer and order details are not kept.
 *
 * @phpstan-import-type SalesRow from OnlineSalesImporter
 */
final class OnlineSalesFile
{
    public const MAX_ROWS = 20000;

    /** Field => headings it may have, best one first (only letters and digits are compared; * = the heading goes on). */
    private const MEESHO = [
        'state' => ['endcustomerstatenew', 'endcustomerstate', 'customerstate', 'placeofsupply'],
        'hsn' => ['hsncode', 'hsn'],
        'rate' => ['gstrate', 'gst', 'taxrate'],
        'qty' => ['quantity', 'qty'],
        'taxable' => ['totaltaxablesalevalue', 'totaltaxablevalue', 'tcstaxableamount', 'taxablevalue'],
        'tax' => ['taxamount', 'totaltax'],
        'total' => ['totalinvoicevalue', 'invoicevalue'],
        'gstin' => ['gstin', 'suppliergstin'],
        'month' => ['monthnumber'],
    ];

    private const MEESHO_NEEDS = ['state' => 'end_customer_state_new', 'hsn' => 'hsn_code', 'rate' => 'gst_rate', 'qty' => 'quantity', 'taxable' => 'total_taxable_sale_value'];

    private const FLIPKART = [
        'gstin' => ['sellergstin'], 'hsn' => ['hsncode'], 'event' => ['eventtype'], 'sub' => ['eventsubtype'], 'qty' => ['itemquantity'],
        'taxable' => ['taxablevalue*'], 'date' => ['buyerinvoicedate'], 'state' => ['customersdeliverystate'], 'buyer' => ['businessgstnumber'],
        'igst_rate' => ['igstrate'], 'cgst_rate' => ['cgstrate'], 'sgst_rate' => ['sgstrate*'],
        'igst' => ['igstamount'], 'cgst' => ['cgstamount'], 'sgst' => ['sgstamount*'],
    ];

    private const FLIPKART_NEEDS = [
        'hsn' => 'HSN Code', 'event' => 'Event Type', 'sub' => 'Event Sub Type', 'qty' => 'Item Quantity', 'taxable' => 'Taxable Value', 'date' => 'Buyer Invoice Date',
        'state' => "Customer's Delivery State", 'igst_rate' => 'IGST Rate', 'cgst_rate' => 'CGST Rate', 'sgst_rate' => 'SGST Rate',
        'igst' => 'IGST Amount', 'cgst' => 'CGST Amount', 'sgst' => 'SGST Amount',
    ];

    /** Flipkart's second sheet: bank offers that Flipkart pays to the seller. */
    private const CASH_BACK = ['document' => ['documenttype'], 'amount' => ['invoiceamount'], 'taxable' => ['taxablevalue*']];

    /** Event Sub Type of Flipkart => [kind, does it count as plus]. A cancelled return is a sale that stays, so it lowers the returns. */
    private const EVENTS = ['sale' => ['sales', true], 'return' => ['returns', true], 'cancellation' => ['returns', true], 'returncancellation' => ['returns', false]];

    /**
     * @param  list<SalesRow>  $rows
     * @param  list<string>  $problems
     * @param  list<string>  $notes
     */
    private function __construct(public readonly array $rows, public readonly array $problems, public readonly bool $hasReturnColumn = false, public readonly array $notes = []) {}

    /** @param  bool  $returns  read it as the return file */
    public static function meesho(string $path, bool $returns): self
    {
        $label = $returns ? 'Return file' : 'Sales file';
        [$map, $cells, $keys] = self::sheet(self::book($path, $label), self::MEESHO, self::MEESHO_NEEDS)
            ?? throw self::wrongFile("{$label} is not a Meesho GST report", self::MEESHO_NEEDS);
        $hasReturnColumn = array_filter($keys, fn (string $k): bool => str_contains($k, 'return')) !== [];
        $rows = $problems = [];
        foreach ($cells as $rowNo => $line) {
            $v = array_map(fn (string $column): string => self::text($line[$column] ?? null), $map);
            // Blank line, or a total line under the table.
            if ($v['state'] === '' && $v['hsn'] === '' && $v['rate'] === '') {
                continue;
            }
            $num = array_map(self::number(...), array_intersect_key($v, ['qty' => 1, 'taxable' => 1, 'tax' => 1, 'total' => 1]));
            $rate = self::number(rtrim($v['rate'], '% '));
            if ($rate === null || $num['qty'] === null || $num['taxable'] === null) {
                $problems[] = "{$label}, row {$rowNo}: GST rate, quantity or taxable value is not a number.";

                continue;
            }
            // A cell formatted as a percentage is read as 0.05.
            if ($rate->isPositive() && $rate->isLessThan(1) && ! str_contains($v['rate'], '%')) {
                $rate = $rate->multipliedBy(100);
            }
            $rows[] = [
                'kind' => $returns ? 'returns' : 'sales', 'row' => $rowNo, 'state' => $v['state'], 'hsn' => $v['hsn'], 'rate' => (string) $rate->strippedOfTrailingZeros(),
                'gstin' => strtoupper($v['gstin'] ?? ''), 'month' => isset($v['month']) && ctype_digit($v['month']) ? $v['month'] : null,
                'qty' => $num['qty'], 'taxable' => $num['taxable'],
                'total' => $num['total'] ?? $num['taxable']->plus($num['tax'] ?? $num['taxable']->multipliedBy($rate)->dividedByExact(100)),
            ];
        }

        return new self($returns ? self::positive($rows) : $rows, $problems, $hasReturnColumn);
    }

    /**
     * Returns may be written as minus amounts; they are kept here as plain amounts to take off the sales.
     *
     * @param  list<SalesRow>  $rows
     * @return list<SalesRow>
     */
    private static function positive(array $rows): array
    {
        $flip = [];
        foreach (['qty', 'taxable', 'total'] as $k) {
            $flip[$k] = Money::sum(array_column($rows, $k))->isNegative();
        }

        return array_map(function (array $r) use ($flip): array {
            foreach (['qty', 'taxable', 'total'] as $k) {
                $r[$k] = $flip[$k] ? $r[$k]->negated() : $r[$k];
            }

            return $r;
        }, $rows);
    }

    public static function flipkart(string $path): self
    {
        $book = self::book($path, 'The file');
        [$map, $cells] = self::sheet($book, self::FLIPKART, self::FLIPKART_NEEDS) ?? throw self::wrongFile('This is not a Flipkart sales report', self::FLIPKART_NEEDS);
        $rows = $problems = $business = [];
        foreach ($cells as $rowNo => $line) {
            $v = array_map(fn (string $column): string => trim(self::text($line[$column] ?? null), '" '), $map);
            if ($v['event'] === '' && $v['hsn'] === '' && $v['state'] === '') {
                continue;
            }
            $num = array_map(self::number(...), array_intersect_key($v, ['qty' => 1, 'taxable' => 1, 'igst_rate' => 1, 'cgst_rate' => 1, 'sgst_rate' => 1, 'igst' => 1, 'cgst' => 1, 'sgst' => 1]));
            $day = preg_match('/^(\d{4}-\d{2})-\d{2}/', $v['date'], $m) === 1 ? $m[1] : null;
            if (in_array(null, $num, true) || $day === null) {
                $problems[] = "Sales Report, row {$rowNo}: quantity, taxable value, GST or invoice date can not be read.";

                continue;
            }
            $event = self::EVENTS[strtolower((string) preg_replace('/[^A-Za-z]/', '', $v['sub']))] ?? null;
            if ($event === null) {
                $problems[] = "Sales Report, row {$rowNo}: event \"{$v['event']} / {$v['sub']}\" is not known.";

                continue;
            }
            // Returns are minus amounts in the report, but their quantity is not: the event decides, not the sign.
            $amount = fn (BigDecimal $n): BigDecimal => $event[1] ? $n->abs() : $n->abs()->negated();
            $taxable = $amount($num['taxable']);
            $total = $amount($num['taxable']->plus($num['igst'])->plus($num['cgst'])->plus($num['sgst']));
            if (preg_match('/^\d{2}[A-Z0-9]{13}$/i', $v['buyer'] ?? '') === 1) {
                $business[] = $event[0] === 'sales' ? $total : $total->negated();

                continue;
            }
            $rows[] = [
                'kind' => $event[0], 'row' => $rowNo, 'state' => $v['state'], 'hsn' => $v['hsn'],
                'rate' => (string) $num['igst_rate']->plus($num['cgst_rate'])->plus($num['sgst_rate'])->strippedOfTrailingZeros(),
                'gstin' => strtoupper($v['gstin'] ?? ''), 'month' => $day, 'qty' => $amount($num['qty']), 'taxable' => $taxable, 'total' => $total,
            ];
        }
        $notes = [];
        if ($business !== []) {
            $notes[] = count($business).' rows (net '.Money::format(Money::sum($business)).') are sales to buyers with a GSTIN. They are B2B, so they are left out here: enter them as normal sales bills.';
        }
        [$cashMap, $cashRows] = self::sheet($book, self::CASH_BACK, self::CASH_BACK) ?? [[], []];
        $cash = fn (string $field): BigDecimal => Money::sum(array_map(fn (array $r): BigDecimal => self::number(self::text($r[$cashMap[$field]] ?? null)) ?? BigDecimal::zero(), $cashRows));
        if ($cashRows !== [] && ! $cash('taxable')->isZero()) {
            $notes[] = 'Cash Back Report: '.Money::format($cash('taxable')).' taxable ('.Money::format($cash('amount')).' with GST) of bank offers paid by Flipkart is not included.';
        }

        return new self($rows, $problems, notes: $notes);
    }

    private static function book(string $path, string $label): Spreadsheet
    {
        $file = Storage::disk('local')->path($path);
        try {
            $reader = new Xlsx;
            $reader->setReadDataOnly(true);
            foreach ($reader->listWorksheetInfo($file) as $info) {
                if ($info['totalRows'] > self::MAX_ROWS + 10) {
                    throw new DomainException("{$label}: too many rows (max ".self::MAX_ROWS.').', 'VALIDATION_FAILED', ['file' => ['Too many rows.']]);
                }
            }

            return $reader->load($file);
        } catch (DomainException $e) {
            throw $e;
        } catch (Throwable) {
            throw new DomainException("{$label} could not be read. If you downloaded a ZIP, unzip it and choose the .xlsx inside it.", 'VALIDATION_FAILED', ['file' => ['Not an Excel file.']]);
        }
    }

    /**
     * The first sheet with all the needed headings in its first rows.
     *
     * @param  array<string, list<string>>  $headings
     * @param  array<string, mixed>  $needed  keyed by field
     * @return array{0: array<string, string>, 1: array<int, array<string, mixed>>, 2: array<string, string>}|null field => column, the rows under the headings, all headings
     */
    private static function sheet(Spreadsheet $book, array $headings, array $needed): ?array
    {
        foreach ($book->getAllSheets() as $sheet) {
            $rows = $sheet->toArray(null, false, false, true);
            foreach (array_slice($rows, 0, 10, true) as $n => $line) {
                $keys = array_map(fn (mixed $h): string => (string) preg_replace('/[^a-z0-9]/', '', strtolower(self::text($h))), $line);
                $map = [];
                foreach ($headings as $field => $names) {
                    foreach ($names as $name) {
                        $found = array_filter($keys, fn (string $k): bool => str_ends_with($name, '*') ? str_starts_with($k, rtrim($name, '*')) : $k === $name);
                        if ($found !== []) {
                            $map[$field] = (string) array_key_first($found);
                            break;
                        }
                    }
                }
                if (array_diff_key($needed, $map) === []) {
                    return [$map, array_filter($rows, fn (int $row): bool => $row > $n, ARRAY_FILTER_USE_KEY), $keys];
                }
            }
        }

        return null;
    }

    /** @param array<string, string> $needed */
    private static function wrongFile(string $message, array $needed): DomainException
    {
        return new DomainException($message.'. It needs the columns '.implode(', ', $needed).'.', 'VALIDATION_FAILED', ['file' => ['Columns not found.']]);
    }

    private static function text(mixed $v): string
    {
        if (is_float($v)) {
            // Only a value read from a cell; from here on it is an exact decimal.
            $v = rtrim(rtrim(number_format($v, 4, '.', ''), '0'), '.');
        }

        return is_scalar($v) ? trim((string) preg_replace('/[\s\x{00A0}\x{200B}\x{FEFF}]+/u', ' ', (string) $v)) : '';
    }

    private static function number(string $v): ?BigDecimal
    {
        $v = str_replace([',', ' ', '₹'], '', $v);

        return preg_match('/^-?\d+(\.\d+)?$/', $v) === 1 ? BigDecimal::of($v) : null;
    }
}
