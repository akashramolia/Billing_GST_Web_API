<?php

declare(strict_types=1);

namespace App\Pdf;

/**
 * The invoice print designs (module 19). One list for the seeder, the web pickers and API validation,
 * so a new design is added in one place plus its Blade view.
 */
final class InvoiceDesigns
{
    /** code => [label, short label, Blade view, paper] */
    public const ALL = [
        'classic' => ['Classic (bordered, A4)', 'Classic (A4)', 'pdf.invoices.classic', 'a4'],
        'modern' => ['Modern (clean, A4)', 'Modern (A4)', 'pdf.invoices.modern', 'a4'],
        'compact' => ['Compact (half page, A5)', 'Compact (A5)', 'pdf.invoices.compact', 'a5'],
        'tally' => ['Tally format (A4)', 'Tally format (A4)', 'pdf.invoices.tally', 'a4'],
        'miracle' => ['Miracle format (A4)', 'Miracle format (A4)', 'pdf.invoices.miracle', 'a4'],
    ];

    /** @return list<string> */
    public static function codes(): array
    {
        return array_keys(self::ALL);
    }

    /** @return array<string, string> code => short label, for pickers */
    public static function options(): array
    {
        return array_map(fn (array $d) => $d[1], self::ALL);
    }

    /** "in:classic,modern,..." validation rule. */
    public static function rule(): string
    {
        return 'in:'.implode(',', self::codes());
    }
}
