<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\Plan;
use Illuminate\Database\Seeder;

class PlansSeeder extends Seeder
{
    public function run(): void
    {
        // D4: no limits for now. Keys exist so PlanGate can enforce them later.
        Plan::query()->updateOrCreate(['code' => 'free'], [
            'name' => 'Free',
            'price' => null,
            'interval' => null,
            'limits' => ['max_companies' => null, 'max_vouchers_per_month' => null, 'features' => ['*']],
            'is_active' => true,
            'sort' => 1,
        ]);
    }
}
