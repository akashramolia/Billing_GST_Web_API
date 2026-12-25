<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * One login may work for several subscribers, with a role in each (T-279). users.account_id is from now on
 * the account a person owns; everyone an owner added is a row here.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('account_members', function (Blueprint $table) {
            $table->id();
            $table->foreignId('account_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('account_role_id')->nullable()->constrained()->restrictOnDelete();
            // As the owner of this account wrote them; the person's own profile stays theirs.
            $table->string('name', 100);
            $table->string('mobile', 15)->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->unique(['account_id', 'user_id']);
        });
        // Takes over from company_user.
        Schema::create('account_member_company', function (Blueprint $table) {
            $table->foreignId('account_member_id')->constrained()->cascadeOnDelete();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->primary(['account_member_id', 'company_id']);
        });
        $staff = fn () => DB::table('users')->whereNotNull('account_id')->where('is_owner', false)->whereNull('removed_at');
        DB::table('account_members')->insertUsing(
            ['account_id', 'user_id', 'account_role_id', 'name', 'mobile', 'is_active', 'created_at', 'updated_at'],
            $staff()->select(['account_id', 'id', 'account_role_id', 'name', 'mobile', 'is_active', 'created_at', 'updated_at']),
        );
        DB::table('account_member_company')->insertUsing(['account_member_id', 'company_id'], DB::table('company_user')
            ->join('account_members', 'account_members.user_id', '=', 'company_user.user_id')
            ->select(['account_members.id', 'company_user.company_id']));
        Schema::drop('company_user');
        $staff()->update(['account_id' => null, 'is_active' => true]);
        Schema::table('users', fn (Blueprint $table) => $table->dropConstrainedForeignId('account_role_id'));
    }

    /** Back to one account per person: whoever works for several keeps the first. */
    public function down(): void
    {
        Schema::table('users', fn (Blueprint $table) => $table->foreignId('account_role_id')->nullable()->after('is_owner')->constrained('account_roles')->restrictOnDelete());
        foreach (DB::table('account_members')->orderBy('id')->get() as $m) {
            DB::table('users')->where('id', $m->user_id)->whereNull('account_id')
                ->update(['account_id' => $m->account_id, 'account_role_id' => $m->account_role_id, 'is_active' => $m->is_active]);
        }
        Schema::create('company_user', function (Blueprint $table) {
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->primary(['company_id', 'user_id']);
        });
        DB::table('company_user')->insertUsing(['company_id', 'user_id'], DB::table('account_member_company')
            ->join('account_members', 'account_members.id', '=', 'account_member_company.account_member_id')
            ->join('users', fn ($join) => $join->on('users.id', '=', 'account_members.user_id')->on('users.account_id', '=', 'account_members.account_id'))
            ->select(['account_member_company.company_id', 'account_members.user_id']));
        Schema::dropIfExists('account_member_company');
        Schema::dropIfExists('account_members');
    }
};
