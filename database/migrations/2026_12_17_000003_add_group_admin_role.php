<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Group admin role (T-04A). Platform admins are 'super' or 'group'; a group admin manages only the
 * subscribers whose accounts.admin_id points at them.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('admin_role', 10)->nullable()->after('is_platform_admin');
            $table->boolean('is_active')->default(true)->after('admin_role');
        });
        Schema::table('accounts', function (Blueprint $table) {
            $table->foreignId('admin_id')->nullable()->after('plan_id')->constrained('users')->nullOnDelete();
        });
        DB::table('users')->where('is_platform_admin', true)->update(['admin_role' => 'super']);
    }

    public function down(): void
    {
        Schema::table('accounts', function (Blueprint $table) {
            $table->dropConstrainedForeignId('admin_id');
        });
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['admin_role', 'is_active']);
        });
    }
};
