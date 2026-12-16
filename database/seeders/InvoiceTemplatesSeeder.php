<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\InvoiceTemplate;
use App\Pdf\InvoiceDesigns;
use Illuminate\Database\Seeder;

class InvoiceTemplatesSeeder extends Seeder
{
    public function run(): void
    {
        foreach (InvoiceDesigns::ALL as $code => [$name, , $view, $paper]) {
            InvoiceTemplate::query()->updateOrCreate(['code' => $code], ['name' => $name, 'view' => $view, 'paper' => $paper, 'is_active' => true]);
        }
    }
}
