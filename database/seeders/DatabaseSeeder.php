<?php

declare(strict_types=1);

namespace Database\Seeders;

use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    /** Global reference data only. Company defaults come from CompanyProvisioner. */
    public function run(): void
    {
        $this->call([StatesSeeder::class, UnitsSeeder::class, PlansSeeder::class, InvoiceTemplatesSeeder::class]);
    }
}
