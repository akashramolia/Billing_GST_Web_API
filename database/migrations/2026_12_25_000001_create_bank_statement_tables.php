<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Bank Book with bank statement import (module 25, T-231). */
return new class extends Migration
{
    /**
     * How banks build the password of a statement PDF, as commonly published. A wrong one is harmless: it only does not
     * open the file. New ones are learnt when an admin types a password.
     */
    private const PATTERNS = [
        'HDFC' => ['{cust}'],
        'SBIN' => ['{mobile:-5}{dob:DDMMYY}', '{acct}', '{dob:DDMM}@{mobile:-4}'],
        'ICIC' => ['{name:4:lower}{dob:DDMM}', '{name:4:upper}{dob:DDMM}', '{acct}'],
        'UTIB' => ['{name:4:upper}{dob:DDMM}', '{cust}', '{name:4:upper}{cust}'],
        'KKBK' => ['{cust}'],
        'BARB' => ['{name:4:lower}{dob:DDMM}', '{cust}'],
        'PUNB' => ['{acct}', '{cust}'],
        'UBIN' => ['{name:4:upper}{dob:DDMM}'],
        'CNRB' => ['{cust}'],
        'BKID' => ['{acct}'],
        'IDIB' => ['{acct}'],
        'IBKL' => ['{cust}'],
        'CBIN' => ['{cust}@{dob:DDMMYYYY}'],
        'MAHB' => ['{name:4:lower}{dob:DDMM}'],
        'UCBA' => ['{mobile}'],
        'YESB' => ['{cust}{dob:DDMMYYYY}', '{cust}'],
        'INDB' => ['{name:4:lower}{dob:DDMM}', '{name:4:upper}{dob:DDMM}'],
        'FDRL' => ['{name:4:lower}{dob:DDMM}', '{name:4:upper}{dob:DDMM}'],
        'SIBL' => ['{name:4:upper}{acct:-4}'],
        'KVBL' => ['{cust}'],
        'AUBL' => ['{cust}'],
        'ESFB' => ['{dob:DDMM}{name:3:upper}'],
        'AIRP' => ['{dob:DDMMYYYY}{mobile}'],
    ];

    public function up(): void
    {
        Schema::create('bank_password_patterns', function (Blueprint $table) {
            $table->id();
            $table->char('bank', 4); // first four letters of the bank's IFSC
            $table->string('pattern', 100);
            $table->string('source', 10)->default('known'); // known | learnt
            $table->unsignedInteger('uses')->default(0);
            $table->timestamp('last_used_at')->nullable();
            $table->timestamps();
            $table->unique(['bank', 'pattern']);
        });
        $now = now();
        foreach (self::PATTERNS as $bank => $patterns) {
            foreach ($patterns as $pattern) {
                DB::table('bank_password_patterns')->insert(['bank' => $bank, 'pattern' => $pattern, 'source' => 'known', 'created_at' => $now, 'updated_at' => $now]);
            }
        }

        Schema::create('bank_account_secrets', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignId('ledger_id')->unique()->constrained('ledgers')->cascadeOnDelete();
            $table->text('facts'); // encrypted
            $table->timestamps();
        });

        Schema::create('bank_statements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignId('ledger_id')->constrained('ledgers')->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('file_name', 200);
            $table->string('file_path')->nullable(); // only while the password is awaited
            $table->string('status', 10); // locked | review | done
            $table->date('from_date')->nullable();
            $table->date('to_date')->nullable();
            $table->decimal('opening', 15, 2)->nullable();
            $table->decimal('closing', 15, 2)->nullable();
            $table->boolean('account_mismatch')->default(false);
            $table->timestamps();
            $table->index(['company_id', 'ledger_id']);
        });

        Schema::create('bank_statement_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignId('statement_id')->constrained('bank_statements')->cascadeOnDelete();
            $table->foreignId('ledger_id')->constrained('ledgers')->cascadeOnDelete();
            $table->unsignedSmallInteger('line_no');
            $table->date('date');
            $table->string('narration', 500);
            $table->string('reference', 50)->nullable();
            $table->decimal('withdrawal', 15, 2)->default(0);
            $table->decimal('deposit', 15, 2)->default(0);
            $table->decimal('balance', 15, 2)->nullable();
            $table->boolean('balance_ok')->nullable();
            $table->char('fingerprint', 40);
            $table->string('match_key', 60)->default('');
            $table->foreignId('counter_ledger_id')->nullable()->constrained('ledgers')->nullOnDelete();
            $table->string('status', 10)->default('new'); // new | matched | duplicate | imported
            $table->boolean('selected')->default(true);
            $table->foreignId('voucher_id')->nullable()->constrained('vouchers')->nullOnDelete();
            $table->string('error', 300)->nullable();
            $table->timestamps();
            $table->index(['ledger_id', 'fingerprint']);
            $table->index(['company_id', 'match_key']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bank_statement_lines');
        Schema::dropIfExists('bank_statements');
        Schema::dropIfExists('bank_account_secrets');
        Schema::dropIfExists('bank_password_patterns');
    }
};
