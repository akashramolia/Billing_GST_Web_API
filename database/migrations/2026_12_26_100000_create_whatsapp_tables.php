<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** WhatsApp bill reminders and chat replies (T-282, module 33). */
return new class extends Migration
{
    public function up(): void
    {
        // The customer agreed to get reminders on WhatsApp (Meta asks for this before a business starts a chat).
        Schema::table('ledgers', function (Blueprint $table) {
            $table->boolean('whatsapp_opt_in')->default(false)->after('email');
            $table->timestamp('whatsapp_opt_in_at')->nullable()->after('whatsapp_opt_in');
        });

        Schema::create('whatsapp_settings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->unique()->constrained('companies')->cascadeOnDelete();
            // shared = Aristo's number from the server .env; own = the business's own number in its own Meta app.
            $table->string('channel', 10)->default('shared');
            $table->string('phone_number_id', 40)->nullable();
            $table->string('waba_id', 40)->nullable();
            $table->string('display_phone', 30)->nullable();
            $table->text('access_token')->nullable(); // encrypted
            $table->text('app_secret')->nullable(); // encrypted
            $table->string('verify_token', 64)->nullable();
            $table->string('webhook_key', 64)->nullable()->unique();
            $table->boolean('reminders_auto')->default(false);
            $table->unsignedSmallInteger('remind_before_days')->nullable();
            $table->boolean('remind_on_due')->default(true);
            $table->unsignedSmallInteger('remind_after_days')->nullable();
            $table->boolean('bot_enabled')->default(false);
            $table->timestamps();
            $table->index('phone_number_id');
        });

        Schema::create('whatsapp_messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignId('ledger_id')->nullable()->constrained('ledgers')->nullOnDelete();
            $table->foreignId('voucher_id')->nullable()->constrained('vouchers')->nullOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('direction', 3); // out | in
            $table->string('kind', 20); // reminder, bill, balance, ledger, reply, chat, test
            $table->string('phone', 20);
            $table->string('wa_message_id', 128)->nullable()->unique();
            $table->string('template', 100)->nullable();
            $table->string('body', 1000)->nullable();
            $table->string('status', 15); // sent, delivered, read, failed, skipped, received
            $table->string('error', 500)->nullable();
            // Which scheduled reminder of a bill this was (before-3, due, after-7), so it is sent once.
            $table->string('reminder_key', 20)->nullable();
            $table->timestamp('delivered_at')->nullable();
            $table->timestamp('read_at')->nullable();
            $table->timestamps();
            $table->index(['company_id', 'created_at']);
            $table->unique(['voucher_id', 'reminder_key']);
        });

        // One chat with a WhatsApp user on one number: which business and customer they picked (shared number).
        Schema::create('whatsapp_conversations', function (Blueprint $table) {
            $table->id();
            $table->string('phone_number_id', 40);
            $table->string('wa_id', 20);
            $table->foreignId('company_id')->nullable()->constrained('companies')->nullOnDelete();
            $table->foreignId('ledger_id')->nullable()->constrained('ledgers')->nullOnDelete();
            $table->json('choices')->nullable();
            $table->timestamp('last_inbound_at')->nullable();
            $table->timestamps();
            $table->unique(['phone_number_id', 'wa_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('whatsapp_conversations');
        Schema::dropIfExists('whatsapp_messages');
        Schema::dropIfExists('whatsapp_settings');
        Schema::table('ledgers', function (Blueprint $table) {
            $table->dropColumn(['whatsapp_opt_in', 'whatsapp_opt_in_at']);
        });
    }
};
