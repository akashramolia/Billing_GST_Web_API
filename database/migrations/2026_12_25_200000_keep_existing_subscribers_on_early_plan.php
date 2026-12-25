<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Everyone who signed up before the paid plans keeps every feature (module 32): the old Free plan, with its
 * subscribers, becomes "Early subscriber". PlansSeeder, which runs next, adds the new limited Free plan.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('plans')->where('code', 'free')->update([
            'code' => 'early', 'name' => 'Early subscriber', 'is_active' => false, 'sort' => 9, 'updated_at' => now(),
            'limits' => json_encode(['max_companies' => null, 'max_users' => null, 'features' => ['*']]),
        ]);
    }

    public function down(): void
    {
        $early = DB::table('plans')->where('code', 'early')->value('id');
        if ($early === null) {
            return;
        }
        $free = DB::table('plans')->where('code', 'free')->value('id');
        if ($free !== null) {
            DB::table('accounts')->where('plan_id', $free)->update(['plan_id' => $early]);
            DB::table('subscriptions')->where('plan_id', $free)->update(['plan_id' => $early]);
            DB::table('plans')->where('id', $free)->delete();
        }
        DB::table('plans')->where('id', $early)->update(['code' => 'free', 'name' => 'Free', 'is_active' => true, 'sort' => 1]);
    }
};
