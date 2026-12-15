<?php

declare(strict_types=1);

namespace Database\Seeders;

use Illuminate\Database\Seeder;

/** Idempotent reference data, safe to run on every deploy. */
class ReferenceDataSeeder extends Seeder
{
    public function run(): void
    {
        $this->call([StatesSeeder::class, UnitsSeeder::class, PlansSeeder::class, InvoiceTemplatesSeeder::class]);
    }
}
