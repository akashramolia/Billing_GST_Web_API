<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Akash, 25 Dec 2026: the paid plans limit the current subscribers too (module 32). The old Free plan, which had
 * everything, becomes Basic with its subscribers on it. Nothing they entered is deleted.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('plans')->where('code', 'free')->update([
            'name' => 'Basic', 'limits' => json_encode(['max_companies' => 1, 'max_users' => 1, 'features' => []]), 'updated_at' => now(),
        ]);
        // Basic has no Tally sync. As after "Disconnect": bills that came from Tally can be changed here again,
        // and connecting the same Tally company later continues where it stopped.
        $companies = DB::table('companies')->whereIn('account_id', DB::table('accounts')->whereIn('plan_id', DB::table('plans')->where('code', 'free')->select('id'))->select('id'))->select('id');
        $connections = DB::table('tally_connections')->where('purpose', 'sync')->where('status', '!=', 'off')->whereIn('company_id', $companies)->pluck('id');
        DB::table('tally_tasks')->whereIn('connection_id', $connections)->delete();
        DB::table('tally_connections')->whereIn('id', $connections)->update([
            'status' => 'off', 'token_hash' => null, 'pair_code_hash' => null, 'device_name' => null, 'open_companies' => null, 'problem' => null,
            'last_seen_at' => null, 'tally_seen_at' => null, 'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        DB::table('plans')->where('code', 'free')->update([
            'name' => 'Free', 'limits' => json_encode(['max_companies' => null, 'max_users' => null, 'features' => ['*']]), 'updated_at' => now(),
        ]);
    }
};
