<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** GST tax masters: the GST rates a company uses (T-246). Every company starts with the usual slabs, 40% included. */
return new class extends Migration
{
    private const RATES = ['0', '5', '12', '18', '28', '40'];

    public function up(): void
    {
        Schema::create('gst_rates', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->decimal('rate', 5, 2);
            $table->string('name', 100)->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->unique(['company_id', 'rate']);
        });
        $now = now();
        foreach (DB::table('companies')->orderBy('id')->pluck('id') as $company) {
            // Rates that came in from Tally (3% on gold) stay usable too.
            $used = DB::table('products')->where('company_id', $company)->distinct()->pluck('gst_rate')
                ->merge(DB::table('voucher_items')->join('vouchers', 'vouchers.id', '=', 'voucher_items.voucher_id')->where('vouchers.company_id', $company)->distinct()->pluck('voucher_items.gst_rate'));
            $rates = collect(self::RATES)->merge($used)->map(fn ($rate): string => number_format((float) $rate, 2, '.', ''))->unique();
            DB::table('gst_rates')->insert($rates->map(fn (string $rate): array => ['company_id' => $company, 'rate' => $rate, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now])->values()->all());
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('gst_rates');
    }
};
