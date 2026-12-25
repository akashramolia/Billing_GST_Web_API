<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Plans for group admins, who manage several subscribers (module 32). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('plans', fn (Blueprint $table) => $table->string('audience', 20)->default('subscriber')->after('name'));
        Schema::table('users', fn (Blueprint $table) => $table->foreignId('admin_plan_id')->nullable()->after('admin_role')->constrained('plans')->nullOnDelete());
    }

    public function down(): void
    {
        Schema::table('users', fn (Blueprint $table) => $table->dropConstrainedForeignId('admin_plan_id'));
        Schema::table('plans', fn (Blueprint $table) => $table->dropColumn('audience'));
    }
};
