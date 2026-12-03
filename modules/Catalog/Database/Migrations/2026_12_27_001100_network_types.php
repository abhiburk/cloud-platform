<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Network types (docs/ADMIN_PLAN.md S3e): the network types customers pick (and pay for) are the tenant's, mapped per
 * region to a network offering of that zone's cloud (product_offerings, type network_type), like plans. Today's types
 * keep their offering in the regions of simulated clouds; the Private networks service's own offering settings and
 * per-network charge go (types carry the price).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('catalog_network_offerings', function (Blueprint $table): void {
            $table->dropUnique(['provider_offering_id']);
        });
        Schema::table('catalog_network_offerings', function (Blueprint $table): void {
            $table->string('provider_offering_id', 100)->nullable()->change();
        });
        $now = now();
        $regions = DB::table('catalog_regions')->join('connections', 'connections.id', '=', 'catalog_regions.connection_id')->where('connections.simulated', true)->pluck('catalog_regions.id');
        foreach (DB::table('catalog_network_offerings')->whereNotNull('provider_offering_id')->get(['id', 'provider_offering_id', 'name']) as $type) {
            foreach ($regions as $region) {
                DB::table('product_offerings')->insertOrIgnore(['id' => (string) Str::uuid7(), 'product_type' => 'network_type', 'product_id' => $type->id, 'region_id' => $region,
                    'offering_id' => $type->provider_offering_id, 'details' => json_encode(['name' => $type->name]), 'created_at' => $now, 'updated_at' => $now]);
            }
        }
        foreach (DB::table('region_services')->where('service_key', 'isolated_networks')->get(['id', 'settings']) as $row) {
            $settings = json_decode((string) $row->settings, true) ?: [];
            unset($settings['network_offerings'], $settings['default_network_offering']);
            DB::table('region_services')->where('id', $row->id)->update(['settings' => json_encode((object) $settings)]);
        }
        DB::table('cloud_service_charges')->where('service_key', 'isolated_networks')->delete();
    }

    public function down(): void
    {
        DB::table('product_offerings')->where('product_type', 'network_type')->delete();
    }
};
