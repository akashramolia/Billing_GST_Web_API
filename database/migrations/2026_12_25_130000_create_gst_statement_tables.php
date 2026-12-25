<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** GSTR-2A / GSTR-2B files downloaded from the GST portal, matched with the purchases (module 27, T-243). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('gst_statements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->char('kind', 2); // 2a | 2b
            $table->char('month', 7); // 2026-12
            $table->string('file_name');
            $table->timestamps();
            $table->unique(['company_id', 'kind', 'month']);
        });

        Schema::create('gst_statement_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('statement_id')->constrained('gst_statements')->cascadeOnDelete();
            $table->char('supplier_gstin', 15);
            $table->string('supplier_name')->nullable();
            $table->char('doc_type', 3); // inv | cn | dn
            $table->string('doc_no', 40);
            $table->date('doc_date')->nullable();
            $table->decimal('value', 15, 2)->default(0);
            $table->decimal('taxable', 15, 2)->default(0);
            $table->decimal('igst', 15, 2)->default(0);
            $table->decimal('cgst', 15, 2)->default(0);
            $table->decimal('sgst', 15, 2)->default(0);
            $table->decimal('cess', 15, 2)->default(0);
            $table->boolean('reverse_charge')->default(false);
            $table->boolean('itc_available')->default(true);
            $table->index(['statement_id', 'supplier_gstin']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('gst_statement_lines');
        Schema::dropIfExists('gst_statements');
    }
};
