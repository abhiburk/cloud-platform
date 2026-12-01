<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Network offerings customers can choose, copied from the cloud and priced like sizes (hourly price + fixed-term offering). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('catalog_network_offerings', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('provider_offering_id', 100)->unique();
            $table->string('code', 60);
            $table->string('name', 100);
            $table->string('description', 500)->nullable();
            $table->jsonb('services');
            $table->boolean('egress_default_allow');
            $table->boolean('is_enabled')->default(false);
            $table->integer('sort')->default(0);
            $table->string('cloudbill_offering', 100)->nullable();
            $table->string('cloudbill_charge_type', 20)->nullable();
            $table->string('cloudbill_meter', 100)->nullable();
            $table->string('cloudbill_billing_cycle', 50)->nullable();
            $table->string('price_unit', 20)->nullable();
            $table->string('term_offering', 100)->nullable();
            $table->timestampTz('missing_at')->nullable();
            $table->timestampsTz();
        });
        DB::statement('ALTER TABLE catalog_network_offerings ADD CONSTRAINT catalog_network_offerings_enabled_priced CHECK (NOT is_enabled OR term_offering IS NOT NULL
            OR (cloudbill_offering IS NOT NULL AND cloudbill_charge_type IS NOT NULL AND price_unit IS NOT NULL))');
    }

    public function down(): void
    {
        Schema::dropIfExists('catalog_network_offerings');
    }
};
