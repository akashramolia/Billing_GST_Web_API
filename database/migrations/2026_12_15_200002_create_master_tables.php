<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('account_groups', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignId('parent_id')->nullable()->constrained('account_groups')->restrictOnDelete();
            $table->string('name');
            $table->string('nature', 20);
            $table->boolean('affects_gross_profit')->default(false);
            $table->boolean('is_system')->default(false);
            $table->string('system_key', 40)->nullable();
            $table->unsignedInteger('sort')->default(0);
            $table->text('notes')->nullable();
            $table->timestamps();
            $table->unique(['company_id', 'name']);
            $table->unique(['company_id', 'system_key']);
        });

        Schema::create('ledgers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignId('group_id')->constrained('account_groups')->restrictOnDelete();
            $table->string('name');
            $table->string('code', 40)->nullable();
            $table->decimal('opening_balance', 15, 2)->default(0);
            $table->string('opening_type', 2)->default('dr');
            $table->boolean('is_system')->default(false);
            $table->string('system_key', 40)->nullable();
            $table->string('party_type', 20)->nullable();
            $table->boolean('gst_applicable')->default(false);
            $table->string('gstin', 15)->nullable();
            $table->string('pan', 10)->nullable();
            $table->text('address')->nullable();
            $table->string('city')->nullable();
            $table->foreignId('state_id')->nullable()->constrained('states')->restrictOnDelete();
            $table->string('pincode', 6)->nullable();
            $table->string('mobile', 20)->nullable();
            $table->string('email')->nullable();
            $table->decimal('credit_limit', 15, 2)->nullable();
            $table->unsignedInteger('credit_days')->nullable();
            $table->string('bank_name')->nullable();
            $table->string('bank_account_no', 40)->nullable();
            $table->string('ifsc', 11)->nullable();
            $table->boolean('maintain_bill_by_bill')->default(false);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();
            $table->unique(['company_id', 'name']);
            $table->unique(['company_id', 'system_key']);
            $table->index(['company_id', 'party_type']);
        });

        Schema::create('units', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->nullable()->constrained('companies')->cascadeOnDelete();
            $table->string('code', 10);
            $table->string('name');
            $table->string('uqc', 3)->nullable();
            $table->unsignedTinyInteger('decimals')->default(0);
            $table->timestamps();
            $table->unique(['company_id', 'code']);
        });

        Schema::create('product_categories', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignId('parent_id')->nullable()->constrained('product_categories')->nullOnDelete();
            $table->string('name');
            $table->timestamps();
            $table->unique(['company_id', 'name']);
        });

        Schema::create('products', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignId('category_id')->nullable()->constrained('product_categories')->nullOnDelete();
            $table->foreignId('unit_id')->constrained('units')->restrictOnDelete();
            $table->string('name');
            $table->string('code', 40)->nullable();
            $table->string('barcode', 64)->nullable();
            $table->string('type', 10)->default('goods');
            $table->string('hsn_sac', 8)->nullable();
            $table->decimal('gst_rate', 5, 2)->default(0);
            $table->decimal('purchase_rate', 15, 4)->default(0);
            $table->decimal('sales_rate', 15, 4)->default(0);
            $table->boolean('rate_includes_tax')->default(false);
            $table->decimal('opening_qty', 15, 3)->default(0);
            $table->decimal('opening_rate', 15, 4)->default(0);
            $table->decimal('min_stock_alert', 15, 3)->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();
            $table->unique(['company_id', 'name']);
            $table->index(['company_id', 'category_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('products');
        Schema::dropIfExists('product_categories');
        Schema::dropIfExists('units');
        Schema::dropIfExists('ledgers');
        Schema::dropIfExists('account_groups');
    }
};
