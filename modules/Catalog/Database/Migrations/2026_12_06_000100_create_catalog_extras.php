<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Options added to a machine and billed on their own, like the public IPv4 address (the Create machine design shows it
 * as a monthly charge). Same rule as sizes: offered only with a CloudBill price.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('catalog_extras', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('code', 60)->unique();
            $table->string('name', 100);
            $table->string('description', 255)->nullable();
            $table->boolean('is_enabled')->default(false);
            $table->string('cloudbill_offering', 100)->nullable();
            $table->string('cloudbill_charge_type', 20)->nullable();
            $table->string('cloudbill_meter', 100)->nullable();
            $table->string('cloudbill_billing_cycle', 50)->nullable();
            $table->string('price_unit', 20)->nullable();
            $table->timestampsTz();
        });
        DB::statement('ALTER TABLE catalog_extras ADD CONSTRAINT catalog_extras_enabled_priced CHECK (NOT is_enabled OR (cloudbill_offering IS NOT NULL AND cloudbill_charge_type IS NOT NULL AND price_unit IS NOT NULL))');
        DB::table('catalog_extras')->insert(['id' => (string) Str::uuid7(), 'code' => 'public_ipv4', 'name' => 'Public IPv4 address',
            'description' => 'Reachable from the internet.', 'created_at' => now(), 'updated_at' => now()]);
    }

    public function down(): void
    {
        Schema::dropIfExists('catalog_extras');
    }
};
