<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Volume plans (docs/VOLUMES.md): fixed sizes of a storage class ("SSD 50 GB"), each made with a fixed-size disk offering
 * per region (product_offerings, type volume_plan), priced as the class per GB. A volume remembers the plan it is on.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('catalog_volume_plans', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('storage_class_id')->constrained('catalog_extras')->restrictOnDelete();
            $table->string('name', 100);
            $table->unsignedInteger('size_gb');
            $table->integer('sort')->default(0);
            $table->boolean('is_enabled')->default(true);
            $table->timestampsTz();
            $table->unique(['storage_class_id', 'size_gb']);
        });
        Schema::table('volumes', function (Blueprint $table): void {
            $table->foreignUuid('volume_plan_id')->nullable()->constrained('catalog_volume_plans')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('volumes', fn (Blueprint $table) => $table->dropConstrainedForeignId('volume_plan_id'));
        Schema::dropIfExists('catalog_volume_plans');
    }
};
