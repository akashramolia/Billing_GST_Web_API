<?php

declare(strict_types=1);

use App\Domain\Access\Permissions;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Several users per subscriber account, each with a role (T-201). Everyone who has a login today is the owner of their account. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('account_roles', function (Blueprint $table) {
            $table->id();
            $table->foreignId('account_id')->constrained()->cascadeOnDelete();
            $table->string('name', 60);
            $table->json('permissions');
            $table->timestamps();
            $table->unique(['account_id', 'name']);
        });
        Schema::table('users', function (Blueprint $table) {
            $table->boolean('is_owner')->default(false)->after('account_id');
            $table->foreignId('account_role_id')->nullable()->after('is_owner')->constrained('account_roles')->restrictOnDelete();
            $table->timestamp('removed_at')->nullable();
        });
        DB::table('users')->whereNotNull('account_id')->update(['is_owner' => true]);
        foreach (DB::table('accounts')->pluck('id') as $id) {
            foreach (Permissions::defaults() as $name => $permissions) {
                DB::table('account_roles')->insert(['account_id' => $id, 'name' => $name, 'permissions' => json_encode($permissions), 'created_at' => now(), 'updated_at' => now()]);
            }
        }
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropConstrainedForeignId('account_role_id');
            $table->dropColumn(['is_owner', 'removed_at']);
        });
        Schema::dropIfExists('account_roles');
    }
};
