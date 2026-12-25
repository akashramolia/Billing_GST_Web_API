<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** A backup can be of one financial year (module 20, T-244); empty = the whole company. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('exports', function (Blueprint $table) {
            $table->foreignId('financial_year_id')->nullable()->after('type')->constrained()->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('exports', function (Blueprint $table) {
            $table->dropConstrainedForeignId('financial_year_id');
        });
    }
};
