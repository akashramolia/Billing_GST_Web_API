<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** E-way bills, e-invoices and the login details of both portals (T-245). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('eway_bills', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('company_id')->constrained()->cascadeOnDelete();
            $t->foreignId('voucher_id')->constrained()->cascadeOnDelete();
            $t->string('status', 10); // pending (no number yet), active, cancelled
            $t->unsignedTinyInteger('sub_type');
            $t->string('sub_type_text', 20)->nullable();
            $t->unsignedTinyInteger('transport_mode');
            $t->unsignedSmallInteger('distance_km');
            $t->string('transporter_id', 15)->nullable();
            $t->string('transporter_name', 100)->nullable();
            $t->string('transport_doc_no', 15)->nullable();
            $t->date('transport_doc_date')->nullable();
            $t->string('vehicle_no', 15)->nullable();
            $t->string('vehicle_type', 1)->default('R');
            $t->string('number', 12)->nullable();
            $t->dateTime('generated_at')->nullable();
            $t->dateTime('valid_until')->nullable();
            $t->dateTime('cancelled_at')->nullable();
            $t->unsignedTinyInteger('cancel_reason')->nullable();
            $t->string('cancel_note', 100)->nullable();
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
            $t->unique(['company_id', 'number']);
            $t->index(['company_id', 'status']);
        });

        Schema::create('e_invoices', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('company_id')->constrained()->cascadeOnDelete();
            $t->foreignId('voucher_id')->unique()->constrained()->cascadeOnDelete();
            $t->string('status', 10); // active, cancelled
            $t->string('irn', 64);
            $t->string('ack_no', 20)->nullable();
            $t->dateTime('ack_at');
            $t->text('signed_qr')->nullable();
            $t->dateTime('cancelled_at')->nullable();
            $t->unsignedTinyInteger('cancel_reason')->nullable();
            $t->string('cancel_note', 100)->nullable();
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
            $t->unique(['company_id', 'irn']);
            $t->index(['company_id', 'status']);
        });

        Schema::create('portal_logins', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('company_id')->constrained()->cascadeOnDelete();
            $t->string('service', 10); // eway, einvoice
            $t->string('username', 100);
            $t->text('password'); // encrypted
            $t->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
            $t->unique(['company_id', 'service']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('portal_logins');
        Schema::dropIfExists('e_invoices');
        Schema::dropIfExists('eway_bills');
    }
};
