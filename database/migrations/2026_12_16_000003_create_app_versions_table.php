<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Mobile app versions; a version marked update_required is blocked (T-123). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('app_versions', function (Blueprint $table) {
            $table->id();
            $table->string('platform', 10);
            $table->string('version', 20);
            $table->boolean('update_required')->default(false);
            $table->string('store_url', 500)->nullable();
            $table->string('message', 500)->nullable();
            $table->timestamps();
            $table->unique(['platform', 'version']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('app_versions');
    }
};
