<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Companies a user may open (T-276). Users added before this keep the companies their account has today. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('company_user', function (Blueprint $table) {
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->primary(['company_id', 'user_id']);
        });
        DB::table('company_user')->insertUsing(['company_id', 'user_id'], DB::table('users')
            ->join('companies', 'companies.account_id', '=', 'users.account_id')
            ->where('users.is_owner', false)->whereNull('users.removed_at')->whereNull('companies.deleted_at')
            ->select('companies.id', 'users.id'));
    }

    public function down(): void
    {
        Schema::dropIfExists('company_user');
    }
};
