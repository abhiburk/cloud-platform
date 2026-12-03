<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Compute plans (docs/ADMIN_PLAN.md S3a): plans (the existing sizes) sit in a category › tier and are mapped, per
 * region, to that zone's compute offering (`product_offerings`, shared by every product the customer picks). Today's
 * sizes go into "General purpose › Regular" and keep their offering in the regions of the connection they came from.
 * Bandwidth gets an inbound unit next to the outbound one.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('plan_categories', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('name', 100)->unique();
            $table->string('description', 500)->nullable();
            $table->unsignedSmallInteger('sort')->default(0);
            $table->timestampsTz();
        });
        Schema::create('plan_tiers', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('category_id')->constrained('plan_categories')->cascadeOnDelete();
            $table->string('name', 100);
            $table->string('description', 500)->nullable();
            $table->unsignedSmallInteger('sort')->default(0);
            $table->timestampsTz();
            $table->unique(['category_id', 'name']);
        });
        Schema::table('catalog_sizes', function (Blueprint $table): void {
            $table->foreignUuid('tier_id')->nullable()->constrained('plan_tiers')->restrictOnDelete();
            $table->unsignedInteger('included_traffic_gb')->nullable();
            $table->dropUnique(['provider_offering_id']);
        });
        Schema::table('catalog_sizes', function (Blueprint $table): void {
            $table->string('provider_offering_id', 100)->nullable()->change();
        });
        // What a product the customer picks uses in each region's cloud (plan → compute offering; later storage class → disk offering, image → template…).
        Schema::create('product_offerings', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('product_type', 30);
            $table->uuid('product_id');
            $table->foreignUuid('region_id')->constrained('catalog_regions')->cascadeOnDelete();
            $table->string('offering_id', 100);
            $table->jsonb('details')->default('{}');   // e.g. {"custom": true} for a custom compute offering
            $table->timestampsTz();
            $table->unique(['product_type', 'product_id', 'region_id']);
            $table->index(['region_id', 'product_type']);
        });

        $now = now();
        $category = (string) Str::uuid7();
        $tier = (string) Str::uuid7();
        DB::table('plan_categories')->insert(['id' => $category, 'name' => 'General purpose', 'description' => 'Balanced CPU and memory for most workloads.', 'sort' => 1, 'created_at' => $now, 'updated_at' => $now]);
        DB::table('plan_tiers')->insert(['id' => $tier, 'category_id' => $category, 'name' => 'Regular', 'sort' => 1, 'created_at' => $now, 'updated_at' => $now]);
        DB::table('catalog_sizes')->update(['tier_id' => $tier]);
        // shortcut: today's offering ids came from the simulated cloud: they map in the simulated connections' regions.
        $regions = DB::table('catalog_regions')->join('connections', 'connections.id', '=', 'catalog_regions.connection_id')->where('connections.simulated', true)->pluck('catalog_regions.id');
        foreach (DB::table('catalog_sizes')->whereNotNull('provider_offering_id')->get(['id', 'provider_offering_id']) as $size) {
            foreach ($regions as $region) {
                DB::table('product_offerings')->insert(['id' => (string) Str::uuid7(), 'product_type' => 'plan', 'product_id' => $size->id, 'region_id' => $region,
                    'offering_id' => $size->provider_offering_id, 'details' => '{}', 'created_at' => $now, 'updated_at' => $now]);
            }
        }

        if (DB::table('cloud_services')->where('key', 'outbound_traffic')->exists() && ! DB::table('cloud_service_charges')->where('service_key', 'outbound_traffic')->where('unit', 'gb_in')->exists()) {
            DB::table('cloud_service_charges')->insert(['id' => (string) Str::uuid7(), 'service_key' => 'outbound_traffic', 'unit' => 'gb_in', 'extra_id' => null, 'created_at' => $now, 'updated_at' => $now]);
        }
    }

    public function down(): void
    {
        DB::table('cloud_service_charges')->where('service_key', 'outbound_traffic')->where('unit', 'gb_in')->delete();
        Schema::dropIfExists('product_offerings');
        Schema::table('catalog_sizes', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('tier_id');
            $table->dropColumn('included_traffic_gb');
        });
        Schema::dropIfExists('plan_tiers');
        Schema::dropIfExists('plan_categories');
    }
};
