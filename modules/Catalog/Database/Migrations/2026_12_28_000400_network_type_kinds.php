<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * VPC types (docs/NETWORKING.md, VPCs): a network type is a private network or a VPC. A VPC type maps per region to a
 * VPC offering and carries the VPC's price; its tiers use the region's tier network offering (internal) and are
 * free unless the tenant bills them per tier-hour in Cloud services. The region's own "VPC offering" setting goes:
 * each VPC type has its offering per region.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('catalog_network_offerings', function (Blueprint $table): void {
            $table->string('kind', 20)->default('isolated');
        });
        DB::statement("ALTER TABLE catalog_network_offerings ADD CONSTRAINT catalog_network_offerings_kind_chk CHECK (kind IN ('isolated','vpc'))");
        foreach (DB::table('region_services')->where('service_key', 'vpc')->get(['id', 'settings']) as $row) {
            $settings = json_decode((string) $row->settings, true) ?: [];
            unset($settings['vpc_offering']);
            DB::table('region_services')->where('id', $row->id)->update(['settings' => json_encode((object) $settings)]);
        }
        // VPCs are priced by VPC type; tiers by an optional per-tier charge (free until the tenant sets a price).
        DB::table('cloud_service_charges')->where('service_key', 'vpc')->delete();
        if (DB::table('cloud_services')->where('key', 'vpc_tiers')->exists() && ! DB::table('cloud_service_charges')->where('service_key', 'vpc_tiers')->exists()) {
            DB::table('cloud_service_charges')->insert(['id' => (string) Str::uuid7(), 'service_key' => 'vpc_tiers', 'unit' => 'tier_hour', 'extra_id' => null, 'created_at' => now(), 'updated_at' => now()]);
        }
    }

    public function down(): void
    {
        DB::table('cloud_service_charges')->where('service_key', 'vpc_tiers')->delete();
        DB::statement('ALTER TABLE catalog_network_offerings DROP CONSTRAINT catalog_network_offerings_kind_chk');
        Schema::table('catalog_network_offerings', function (Blueprint $table): void {
            $table->dropColumn('kind');
        });
    }
};
