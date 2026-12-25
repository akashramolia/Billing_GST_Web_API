<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Two-way Tally sync (module 24, T-230): one connection per company, what is linked to what, and the connector's work list. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('accounts', function (Blueprint $table) {
            // Off until the platform admin turns it on for a subscriber.
            $table->boolean('tally_sync')->default(false)->after('admin_id');
        });

        Schema::create('tally_connections', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->unique()->constrained('companies')->cascadeOnDelete();
            $table->string('status', 12)->default('off');
            $table->char('pair_code_hash', 64)->nullable()->unique();
            $table->timestamp('pair_code_expires_at')->nullable();
            $table->char('token_hash', 64)->nullable()->unique();
            $table->string('device_name', 100)->nullable();
            $table->string('connector_version', 20)->nullable();
            $table->string('tally_company')->nullable();
            $table->string('tally_guid', 100)->nullable();
            $table->json('open_companies')->nullable();
            $table->date('sync_from')->nullable();
            $table->json('settings')->nullable();
            $table->json('cursors')->nullable();
            $table->string('problem', 500)->nullable();
            $table->timestamp('last_seen_at')->nullable();
            $table->timestamp('tally_seen_at')->nullable();
            $table->timestamp('last_read_at')->nullable();
            $table->timestamp('last_checked_at')->nullable();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('tally_links', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignId('connection_id')->constrained('tally_connections')->cascadeOnDelete();
            $table->string('kind', 12);
            $table->string('tally_guid', 100)->nullable();
            $table->unsignedBigInteger('tally_id')->nullable();
            $table->unsignedBigInteger('tally_alter_id')->nullable();
            $table->string('name')->nullable();
            $table->string('type', 100)->nullable();
            $table->date('date')->nullable();
            $table->decimal('amount', 15, 2)->nullable();
            $table->unsignedBigInteger('record_id')->nullable();
            $table->string('origin', 6);
            $table->string('state', 10);
            $table->string('reason', 30)->nullable();
            $table->string('message', 500)->nullable();
            $table->json('data')->nullable();
            $table->char('tally_hash', 40)->nullable();
            $table->char('aristo_hash', 40)->nullable();
            $table->timestamp('synced_at')->nullable();
            $table->timestamps();
            $table->unique(['connection_id', 'kind', 'tally_guid']);
            $table->index(['connection_id', 'kind', 'state', 'date']);
            $table->index(['connection_id', 'kind', 'tally_id']);
            $table->index(['company_id', 'kind', 'record_id']);
        });

        Schema::create('tally_tasks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignId('connection_id')->constrained('tally_connections')->cascadeOnDelete();
            $table->foreignId('link_id')->nullable()->constrained('tally_links')->cascadeOnDelete();
            $table->string('op', 10);
            $table->string('purpose', 12);
            $table->json('request');
            $table->string('status', 10)->default('waiting');
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->string('error', 500)->nullable();
            $table->string('result_path')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->timestamp('done_at')->nullable();
            $table->timestamps();
            $table->index(['connection_id', 'status', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tally_tasks');
        Schema::dropIfExists('tally_links');
        Schema::dropIfExists('tally_connections');
        Schema::table('accounts', function (Blueprint $table) {
            $table->dropColumn('tally_sync');
        });
    }
};
