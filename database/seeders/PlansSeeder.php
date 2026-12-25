<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\Plan;
use Illuminate\Database\Seeder;

/**
 * The plans Aristo starts with (module 32). Runs on every deploy, so it only adds a missing plan and
 * never changes one: prices, limits and features are edited in the admin panel.
 */
class PlansSeeder extends Seeder
{
    private const SILVER = ['eway_bill', 'gst_lookup', 'purchase_pdf', 'xml_transfer'];

    private const GOLD = [...self::SILVER, 'e_invoice', 'gst_matching', 'online_sales'];

    public function run(): void
    {
        $plans = [
            'free' => ['Free', null, 1, 1, []],
            'silver' => ['Silver', '1499', 2, 3, self::SILVER],
            'gold' => ['Gold', '2999', 5, 10, self::GOLD],
            'platinum' => ['Platinum', '4999', null, null, ['*']],
        ];
        $sort = 0;
        foreach ($plans as $code => [$name, $price, $companies, $users, $features]) {
            Plan::query()->firstOrCreate(['code' => $code], [
                'name' => $name, 'price' => $price, 'interval' => $price === null ? null : 'year', 'is_active' => true, 'sort' => ++$sort,
                'limits' => ['max_companies' => $companies, 'max_users' => $users, 'features' => $features],
            ]);
        }
    }
}
