<?php

declare(strict_types=1);

namespace App\Domain\Backup;

use Illuminate\Database\Query\Builder;
use Maatwebsite\Excel\Concerns\FromQuery;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithMapping;
use Maatwebsite\Excel\Concerns\WithTitle;

/** One table of the company backup or the Excel export as a sheet: a header row with the column names, then every row. */
final class TableSheet implements FromQuery, WithHeadings, WithMapping, WithTitle
{
    /**
     * @param  list<string>  $columns
     * @param  (\Closure(string, mixed): mixed)|null  $format  column and value => what goes into the cell
     */
    public function __construct(private readonly Builder $query, private readonly array $columns, private readonly string $title = 'Worksheet', private readonly ?\Closure $format = null) {}

    public function title(): string
    {
        return $this->title;
    }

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

        return array_map(fn (string $column) => self::cell($this->format ? ($this->format)($column, $values[$column] ?? null) : $values[$column] ?? null), $this->columns);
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
