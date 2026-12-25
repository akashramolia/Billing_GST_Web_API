<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Salesmen, challans / proforma, stock voucher, GST expense and fixed asset vouchers (T-239..T-242). */
return new class extends Migration
{
    /** New voucher types and the prefix of their numbers. Written out here so the migration never changes meaning. */
    private const SERIES = [
        'delivery_challan' => 'DC', 'proforma' => 'PI', 'purchase_challan' => 'PCH',
        'stock_journal' => 'STK', 'gst_expense' => 'EXP', 'asset_purchase' => 'AST',
    ];

    public function up(): void
    {
        Schema::create('salesmen', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->restrictOnDelete();
            $table->string('name', 100);
            $table->string('mobile', 20)->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->unique(['company_id', 'name']);
        });

        Schema::table('vouchers', function (Blueprint $table) {
            $table->foreignId('salesman_id')->nullable()->after('party_ledger_id')->constrained('salesmen')->restrictOnDelete();
            // The invoice that billed this challan or proforma.
            $table->foreignId('billed_in_id')->nullable()->after('original_voucher_id')->constrained('vouchers')->restrictOnDelete();
            // False = GST on this expense / asset can not be claimed, so it is part of the cost.
            $table->boolean('itc_eligible')->default(true)->after('reverse_charge');
        });

        foreach (DB::table('financial_years')->orderBy('id')->get(['id', 'company_id', 'label']) as $fy) {
            foreach (self::SERIES as $type => $prefix) {
                DB::table('voucher_series')->insert([
                    'company_id' => $fy->company_id, 'financial_year_id' => $fy->id, 'voucher_type' => $type, 'name' => 'Default',
                    'prefix' => $prefix.'/'.substr($fy->label, 2).'/', 'suffix' => '', 'next_number' => 1, 'padding' => 4, 'is_default' => true,
                    'created_at' => now(), 'updated_at' => now(),
                ]);
            }
        }
    }

    public function down(): void
    {
        Schema::table('vouchers', function (Blueprint $table) {
            $table->dropConstrainedForeignId('salesman_id');
            $table->dropConstrainedForeignId('billed_in_id');
            $table->dropColumn('itc_eligible');
        });
        DB::table('voucher_series')->whereIn('voucher_type', array_keys(self::SERIES))->delete();
        Schema::dropIfExists('salesmen');
    }
};
