<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\InvoiceTemplate;
use Illuminate\Database\Seeder;

class InvoiceTemplatesSeeder extends Seeder
{
    public const TEMPLATES = [
        ['classic', 'Classic (bordered, A4)', 'pdf.invoices.classic', 'a4'],
        ['modern', 'Modern (clean, A4)', 'pdf.invoices.modern', 'a4'],
        ['compact', 'Compact (half page, A5)', 'pdf.invoices.compact', 'a5'],
    ];

    public function run(): void
    {
        foreach (self::TEMPLATES as [$code, $name, $view, $paper]) {
            InvoiceTemplate::query()->updateOrCreate(['code' => $code], ['name' => $name, 'view' => $view, 'paper' => $paper, 'is_active' => true]);
        }
    }
}
