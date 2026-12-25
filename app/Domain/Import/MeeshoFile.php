<?php

declare(strict_types=1);

namespace App\Domain\Import;

use App\Domain\Exceptions\DomainException;
use App\Support\Money;
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\Reader\Xlsx;
use Throwable;

/**
 * Reads one Excel file of Meesho's GST report: tcs_sales or tcs_sales_return (module 28). Columns are found by their
 * heading, so their order and any extra columns do not matter. Buyer and order details are not kept.
 */
final class MeeshoFile
{
    public const MAX_ROWS = 20000;

    /** Field => headings it may have, best one first (only letters and digits are compared). */
    private const HEADINGS = [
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

    private const REQUIRED = ['state' => 'end_customer_state_new', 'hsn' => 'hsn_code', 'rate' => 'gst_rate', 'qty' => 'quantity', 'taxable' => 'total_taxable_sale_value'];

    /**
     * @param  list<array{row: int, state: string, hsn: string, rate: string, gstin: string, month: ?int, qty: BigDecimal, taxable: BigDecimal, total: BigDecimal}>  $rows
     * @param  list<string>  $problems
     */
    private function __construct(public readonly array $rows, public readonly array $problems, public readonly bool $hasReturnColumn) {}

    /** @param  bool  $returns  read it as the return file */
    public static function read(string $path, bool $returns): self
    {
        $label = $returns ? 'Return file' : 'Sales file';
        [$map, $hasReturnColumn, $cells] = self::sheet(Storage::disk('local')->path($path), $label);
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
                'row' => $rowNo, 'state' => $v['state'], 'hsn' => $v['hsn'], 'rate' => (string) $rate->strippedOfTrailingZeros(),
                'gstin' => strtoupper($v['gstin'] ?? ''), 'month' => isset($v['month']) && ctype_digit($v['month']) ? (int) $v['month'] : null,
                'qty' => $num['qty'], 'taxable' => $num['taxable'],
                'total' => $num['total'] ?? $num['taxable']->plus($num['tax'] ?? $num['taxable']->multipliedBy($rate)->dividedByExact(100)),
            ];
        }

        return new self($returns ? self::positive($rows) : $rows, $problems, $hasReturnColumn);
    }

    /**
     * Returns may be written as minus amounts; they are kept here as plain amounts to take off the sales.
     *
     * @param  list<array{row: int, state: string, hsn: string, rate: string, gstin: string, month: ?int, qty: BigDecimal, taxable: BigDecimal, total: BigDecimal}>  $rows
     * @return list<array{row: int, state: string, hsn: string, rate: string, gstin: string, month: ?int, qty: BigDecimal, taxable: BigDecimal, total: BigDecimal}>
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

    /** @return array{0: array<string, string>, 1: bool, 2: array<int, array<string, mixed>>} field => column, has a column about returns, rows */
    private static function sheet(string $file, string $label): array
    {
        try {
            $reader = new Xlsx;
            $reader->setReadDataOnly(true);
            foreach ($reader->listWorksheetInfo($file) as $info) {
                if ($info['totalRows'] > self::MAX_ROWS + 10) {
                    throw new DomainException("{$label}: too many rows (max ".self::MAX_ROWS.').', 'VALIDATION_FAILED', ['file' => ['Too many rows.']]);
                }
            }
            $book = $reader->load($file);
        } catch (DomainException $e) {
            throw $e;
        } catch (Throwable) {
            throw new DomainException("{$label} could not be read. Unzip the file from Meesho and choose the .xlsx inside it.", 'VALIDATION_FAILED', ['file' => ['Not an Excel file.']]);
        }

        $missing = self::REQUIRED;
        foreach ($book->getAllSheets() as $sheet) {
            $rows = $sheet->toArray(null, false, false, true);
            foreach (array_slice($rows, 0, 10, true) as $n => $line) {
                $keys = array_map(fn (mixed $h): string => (string) preg_replace('/[^a-z0-9]/', '', strtolower(self::text($h))), $line);
                $map = [];
                foreach (self::HEADINGS as $field => $names) {
                    foreach ($names as $name) {
                        $column = array_search($name, $keys, true);
                        if ($column !== false) {
                            $map[$field] = (string) $column;
                            break;
                        }
                    }
                }
                $lacks = array_diff_key(self::REQUIRED, $map);
                if ($lacks === []) {
                    $hasReturnColumn = array_filter($keys, fn (string $k): bool => str_contains($k, 'return')) !== [];

                    return [$map, $hasReturnColumn, array_filter($rows, fn (int $row): bool => $row > $n, ARRAY_FILTER_USE_KEY)];
                }
                $missing = count($lacks) < count($missing) ? $lacks : $missing;
            }
        }

        throw new DomainException("{$label} is not a Meesho GST report: column ".implode(', ', $missing).' not found.', 'VALIDATION_FAILED', ['file' => ['Columns not found.']]);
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
