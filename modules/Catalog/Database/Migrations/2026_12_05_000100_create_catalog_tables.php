<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * What customers can choose: regions, images and machine sizes, copied from the cloud provider (sync) and curated by
 * staff. New items start hidden. Prices are never stored: a size points to a CloudBill price (offering + how it is
 * charged) and is quoted by CloudBill per customer. Items the provider no longer has keep their row (history) with
 * `missing_at` set and are hidden.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('catalog_regions', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('provider_zone_id', 100)->unique();
            $table->string('code', 60);
            $table->string('name', 100);
            $table->string('location', 100)->nullable();
            $table->boolean('is_enabled')->default(false);
            $table->integer('sort')->default(0);
            $table->timestampTz('missing_at')->nullable();
            $table->timestampsTz();
        });

        Schema::create('catalog_images', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('region_id')->constrained('catalog_regions')->cascadeOnDelete();
            $table->string('provider_template_id', 100);
            $table->string('name', 100);
            $table->string('os_family', 30);
            $table->integer('min_disk_gb')->default(0);
            $table->boolean('is_enabled')->default(false);
            $table->integer('sort')->default(0);
            $table->timestampTz('missing_at')->nullable();
            $table->timestampsTz();
            $table->unique(['region_id', 'provider_template_id']);
        });

        Schema::create('catalog_sizes', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('provider_offering_id', 100)->unique();
            $table->string('code', 60);
            $table->string('name', 100);
            $table->integer('cpu');
            $table->integer('memory_mb');
            $table->integer('disk_gb');
            $table->boolean('is_enabled')->default(false);
            $table->integer('sort')->default(0);
            // The CloudBill price this size is sold at: offering code and how it is charged.
            $table->string('cloudbill_offering', 100)->nullable();
            $table->string('cloudbill_charge_type', 20)->nullable();
            $table->string('cloudbill_meter', 100)->nullable();
            $table->string('cloudbill_billing_cycle', 50)->nullable();
            $table->string('price_unit', 20)->nullable();
            $table->timestampTz('missing_at')->nullable();
            $table->timestampsTz();
        });
        // A size customers can see always has a price to quote.
        DB::statement('ALTER TABLE catalog_sizes ADD CONSTRAINT catalog_sizes_enabled_priced CHECK (NOT is_enabled OR (cloudbill_offering IS NOT NULL AND cloudbill_charge_type IS NOT NULL AND price_unit IS NOT NULL))');
    }

    public function down(): void
    {
        Schema::dropIfExists('catalog_sizes');
        Schema::dropIfExists('catalog_images');
        Schema::dropIfExists('catalog_regions');
    }
};
