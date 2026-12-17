<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * T-076: vouchers used to store the company default design at creation, so a later change of the
 * default never applied. Clear them so every invoice follows the company default (pre-launch data).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('vouchers')->update(['template' => null]);
    }

    public function down(): void
    {
        // Not reversible: the stored value was only a copy of the default.
    }
};
