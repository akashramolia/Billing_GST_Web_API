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
    private const PREMIUM = ['eway_bill', 'gst_lookup', 'purchase_pdf', 'xml_transfer'];

    private const ELITE = [...self::PREMIUM, 'e_invoice', 'gst_matching', 'online_sales'];

    public function run(): void
    {
        $plans = [
            'free' => ['Basic', null, 1, 1, []],
            'premium' => ['Premium', '1499', 2, 3, self::PREMIUM],
            'elite' => ['Elite', '2999', 5, 10, self::ELITE],
            'ultimate' => ['Ultimate', '4999', null, null, ['*']],
            // Held by a group admin; companies, users and features are for each of their subscribers.
            'partner' => ['Partner', '14999', 5, 10, self::ELITE, 25],
        ];
        $sort = 0;
        foreach ($plans as $code => $plan) {
            [$name, $price, $companies, $users, $features] = $plan;
            $subscribers = $plan[5] ?? null;
            Plan::query()->firstOrCreate(['code' => $code], [
                'name' => $name, 'audience' => $subscribers === null ? Plan::SUBSCRIBER : Plan::GROUP_ADMIN, 'price' => $price, 'interval' => $price === null ? null : 'year', 'is_active' => true, 'sort' => ++$sort,
                'limits' => ['max_companies' => $companies, 'max_users' => $users, 'features' => $features] + ($subscribers === null ? [] : ['max_subscribers' => $subscribers]),
            ]);
        }
    }
}
