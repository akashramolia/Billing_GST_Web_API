<?php

declare(strict_types=1);

namespace App\Exports;

use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithHeadings;

/** Downloadable import template: heading row + one example row (module 21). */
final class ImportTemplateExport implements FromArray, ShouldAutoSize, WithHeadings
{
    /** @param list<string> $headings @param list<string> $sample */
    public function __construct(private readonly array $headings, private readonly array $sample) {}

    public function headings(): array
    {
        return $this->headings;
    }

    public function array(): array
    {
        return [$this->sample];
    }
}
