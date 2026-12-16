<?php

declare(strict_types=1);

namespace App\Domain\Backup;

use Illuminate\Database\Query\Builder;
use Maatwebsite\Excel\Concerns\FromQuery;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithMapping;

/** One table of the company backup as an Excel sheet: a header row with the column names, then every row. */
final class TableSheet implements FromQuery, WithHeadings, WithMapping
{
    /** @param list<string> $columns */
    public function __construct(private readonly Builder $query, private readonly array $columns) {}

    public function query(): Builder
    {
        return $this->query;
    }

    /** @return list<string> */
    public function headings(): array
    {
        return $this->columns;
    }

    /** @return list<mixed> */
    public function map(mixed $row): array
    {
        $values = (array) $row;

        return array_map(fn (string $column) => self::cell($values[$column] ?? null), $this->columns);
    }

    /** Text that Excel would read as a formula is kept as text (SECURITY §4 formula injection). */
    private static function cell(mixed $value): mixed
    {
        if (is_string($value) && $value !== '' && ! is_numeric($value) && in_array($value[0], ['=', '+', '-', '@'], true)) {
            return "'".$value;
        }

        return $value;
    }
}
