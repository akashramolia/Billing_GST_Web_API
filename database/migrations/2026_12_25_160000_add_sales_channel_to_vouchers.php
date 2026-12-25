<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Monthly state-wise bills of an online marketplace such as Meesho (T-260). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('vouchers', function (Blueprint $table) {
            // Set on a bill that adds up many small online sales: always B2C small in GSTR-1, whatever its total.
            $table->string('sales_channel', 20)->nullable()->after('note_type');
            // False = the products on it are only HSN and rate totals, so stock is left alone.
            $table->boolean('moves_stock')->default(true)->after('sales_channel');
            $table->index(['company_id', 'sales_channel', 'date']);
        });
    }

    public function down(): void
    {
        Schema::table('vouchers', function (Blueprint $table) {
            $table->dropIndex(['company_id', 'sales_channel', 'date']);
            $table->dropColumn(['sales_channel', 'moves_stock']);
        });
    }
};
