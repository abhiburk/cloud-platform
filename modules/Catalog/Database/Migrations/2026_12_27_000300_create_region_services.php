<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * A region's services (docs/ADMIN_PLAN.md §3a): each service's choices in that zone (allowed offerings, the disk
 * offering for volumes…) and, for standalone services only (object storage), another connection serving it. Regions
 * get an optional icon (shown instead of the country flag). The connection's "disk offering for volumes" moves to its
 * regions' Volumes service.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('region_services', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('region_id')->constrained('catalog_regions')->cascadeOnDelete();
            $table->string('service_key', 40);
            $table->foreign('service_key')->references('key')->on('cloud_services')->cascadeOnDelete();
            // Standalone services only: another connection (and its place) serving it here. Null: the region's own.
            $table->foreignUuid('connection_id')->nullable()->constrained('connections')->restrictOnDelete();
            $table->string('provider_zone_id', 100)->nullable();
            $table->jsonb('settings')->default('{}');
            $table->timestampsTz();
            $table->unique(['region_id', 'service_key']);
        });
        Schema::table('catalog_regions', function (Blueprint $table): void {
            $table->string('icon_path')->nullable();
        });

        $now = now();
        foreach (DB::table('connections')->get(['id', 'settings']) as $c) {
            $settings = (array) json_decode((string) $c->settings, true);
            $disk = $settings['volume_disk_offering'] ?? null;
            if (is_string($disk) && $disk !== '') {
                foreach (DB::table('catalog_regions')->where('connection_id', $c->id)->pluck('id') as $region) {
                    DB::table('region_services')->insert(['id' => (string) Str::uuid7(), 'region_id' => $region, 'service_key' => 'volumes',
                        'settings' => json_encode(['disk_offering' => $disk]), 'created_at' => $now, 'updated_at' => $now]);
                }
            }
            unset($settings['volume_disk_offering']);
            DB::table('connections')->where('id', $c->id)->update(['settings' => json_encode((object) $settings)]);
        }
    }

    public function down(): void
    {
        Schema::table('catalog_regions', fn (Blueprint $table) => $table->dropColumn('icon_path'));
        Schema::dropIfExists('region_services');
    }
};
