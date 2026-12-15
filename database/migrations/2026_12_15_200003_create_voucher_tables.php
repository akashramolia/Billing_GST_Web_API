<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('vouchers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->restrictOnDelete();
            $table->foreignId('financial_year_id')->constrained('financial_years')->restrictOnDelete();
            $table->string('voucher_type', 20);
            $table->foreignId('series_id')->constrained('voucher_series')->restrictOnDelete();
            $table->unsignedInteger('number_seq');
            $table->string('voucher_number', 40);
            $table->uuid('client_uuid')->nullable();
            $table->date('date');
            $table->foreignId('party_ledger_id')->nullable()->constrained('ledgers')->restrictOnDelete();
            $table->string('billing_name')->nullable();
            $table->text('billing_address')->nullable();
            $table->string('billing_gstin', 15)->nullable();
            $table->string('billing_mobile', 20)->nullable();
            $table->foreignId('cash_bank_ledger_id')->nullable()->constrained('ledgers')->restrictOnDelete();
            $table->foreignId('main_ledger_id')->nullable()->constrained('ledgers')->restrictOnDelete();
            $table->string('reference_no', 50)->nullable();
            $table->date('reference_date')->nullable();
            $table->foreignId('place_of_supply_state_id')->nullable()->constrained('states')->restrictOnDelete();
            $table->boolean('is_interstate')->default(false);
            $table->boolean('reverse_charge')->default(false);
            $table->string('payment_terms')->nullable();
            $table->unsignedInteger('credit_days')->nullable();
            $table->date('due_date')->nullable();
            $table->foreignId('original_voucher_id')->nullable()->constrained('vouchers')->restrictOnDelete();
            $table->string('note_type', 20)->nullable();
            $table->string('reason')->nullable();
            $table->string('payment_mode', 20)->nullable();
            $table->string('cheque_no', 20)->nullable();
            $table->date('cheque_date')->nullable();
            $table->text('narration')->nullable();
            $table->decimal('taxable_total', 15, 2)->default(0);
            $table->decimal('cgst_total', 15, 2)->default(0);
            $table->decimal('sgst_total', 15, 2)->default(0);
            $table->decimal('igst_total', 15, 2)->default(0);
            $table->decimal('round_off', 15, 2)->default(0);
            $table->decimal('grand_total', 15, 2)->default(0);
            $table->string('status', 20)->default('posted');
            $table->timestamp('cancelled_at')->nullable();
            $table->string('cancel_reason')->nullable();
            $table->string('template', 30)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['series_id', 'number_seq']);
            $table->unique(['company_id', 'client_uuid']);
            $table->index(['company_id', 'voucher_type', 'date']);
            $table->index(['company_id', 'date']);
            $table->index(['company_id', 'party_ledger_id']);
        });

        Schema::create('voucher_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('voucher_id')->constrained('vouchers')->cascadeOnDelete();
            $table->unsignedSmallInteger('line_no');
            $table->foreignId('product_id')->nullable()->constrained('products')->restrictOnDelete();
            $table->foreignId('ledger_id')->nullable()->constrained('ledgers')->restrictOnDelete();
            $table->string('description')->nullable();
            $table->string('hsn_sac', 8)->nullable();
            $table->decimal('qty', 15, 3)->default(0);
            $table->foreignId('unit_id')->nullable()->constrained('units')->restrictOnDelete();
            $table->decimal('rate', 15, 4)->default(0);
            $table->decimal('discount_pct', 5, 2)->default(0);
            $table->decimal('discount_amount', 15, 2)->default(0);
            $table->decimal('taxable_amount', 15, 2)->default(0);
            $table->decimal('gst_rate', 5, 2)->default(0);
            $table->decimal('cgst_amount', 15, 2)->default(0);
            $table->decimal('sgst_amount', 15, 2)->default(0);
            $table->decimal('igst_amount', 15, 2)->default(0);
            $table->decimal('line_total', 15, 2)->default(0);
            $table->string('dr_cr', 2)->nullable();
            $table->string('narration')->nullable();
            $table->json('allocations')->nullable();
            $table->index(['product_id']);
        });

        Schema::create('ledger_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->restrictOnDelete();
            $table->foreignId('financial_year_id')->constrained('financial_years')->restrictOnDelete();
            $table->foreignId('voucher_id')->constrained('vouchers')->restrictOnDelete();
            $table->foreignId('ledger_id')->constrained('ledgers')->restrictOnDelete();
            $table->date('date');
            $table->decimal('debit', 15, 2)->default(0);
            $table->decimal('credit', 15, 2)->default(0);
            $table->unsignedSmallInteger('line_no')->default(0);
            $table->index(['company_id', 'ledger_id', 'date']);
            $table->index(['company_id', 'date']);
            $table->index('voucher_id');
        });

        Schema::create('bill_references', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->restrictOnDelete();
            $table->foreignId('ledger_id')->constrained('ledgers')->restrictOnDelete();
            $table->foreignId('voucher_id')->constrained('vouchers')->restrictOnDelete();
            $table->string('ref_type', 20);
            $table->foreignId('against_id')->nullable()->constrained('bill_references')->restrictOnDelete();
            $table->string('bill_no', 50)->nullable();
            $table->date('bill_date');
            $table->date('due_date')->nullable();
            $table->decimal('amount', 15, 2);
            $table->string('dr_cr', 2);
            $table->index(['company_id', 'ledger_id']);
            $table->index('voucher_id');
        });

        Schema::create('stock_movements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->restrictOnDelete();
            $table->foreignId('product_id')->constrained('products')->restrictOnDelete();
            $table->foreignId('voucher_id')->nullable()->constrained('vouchers')->restrictOnDelete();
            $table->foreignId('voucher_item_id')->nullable()->constrained('voucher_items')->nullOnDelete();
            $table->date('date');
            $table->string('direction', 3);
            $table->decimal('qty', 15, 3);
            $table->decimal('rate', 15, 4)->default(0);
            $table->decimal('value', 15, 2)->default(0);
            $table->string('source', 20);
            $table->index(['company_id', 'product_id', 'date']);
            $table->index('voucher_id');
        });

        Schema::create('stock_fifo_layers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignId('product_id')->constrained('products')->cascadeOnDelete();
            $table->foreignId('in_movement_id')->nullable()->constrained('stock_movements')->cascadeOnDelete();
            $table->date('date');
            $table->decimal('qty_in', 15, 3);
            $table->decimal('qty_remaining', 15, 3);
            $table->decimal('rate', 15, 4);
            $table->index(['company_id', 'product_id', 'date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('stock_fifo_layers');
        Schema::dropIfExists('stock_movements');
        Schema::dropIfExists('bill_references');
        Schema::dropIfExists('ledger_entries');
        Schema::dropIfExists('voucher_items');
        Schema::dropIfExists('vouchers');
    }
};
