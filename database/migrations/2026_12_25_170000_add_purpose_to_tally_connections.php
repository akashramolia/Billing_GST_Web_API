<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * An XML import (module 21, T-272) uses the sync's own rules through a connection that exists only while it runs, so a
 * company can have one connection per purpose instead of one in all.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tally_connections', function (Blueprint $table) {
            $table->string('purpose', 10)->default('sync')->after('company_id');
        });
        // The new index comes first: the foreign key on company_id needs one at all times.
        Schema::table('tally_connections', function (Blueprint $table) {
            $table->unique(['company_id', 'purpose']);
        });
        Schema::table('tally_connections', function (Blueprint $table) {
            $table->dropUnique(['company_id']);
        });
    }

    public function down(): void
    {
        Schema::table('tally_connections', function (Blueprint $table) {
            $table->unique(['company_id']);
        });
        Schema::table('tally_connections', function (Blueprint $table) {
            $table->dropUnique(['company_id', 'purpose']);
            $table->dropColumn('purpose');
        });
    }
};
