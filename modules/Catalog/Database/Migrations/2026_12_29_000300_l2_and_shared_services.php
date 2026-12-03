<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * L2 and shared networks as cloud services (docs/NETWORKING.md): L2 networks priced by network type, shared networks
 * free to join. A shared network type may be offered without a price.
 */
return new class extends Migration
{
    public function up(): void
    {
        $now = now();
        $sort = (int) DB::table('cloud_services')->max('sort');
        foreach (['l2_networks', 'shared_networks'] as $key) {
            DB::table('cloud_services')->insertOrIgnore(['key' => $key, 'is_enabled' => false, 'sort' => ++$sort, 'created_at' => $now, 'updated_at' => $now]);
        }
        DB::statement('ALTER TABLE catalog_network_offerings DROP CONSTRAINT catalog_network_offerings_enabled_priced');
        DB::statement("ALTER TABLE catalog_network_offerings ADD CONSTRAINT catalog_network_offerings_enabled_priced CHECK (NOT is_enabled OR kind = 'shared' OR term_offering IS NOT NULL
            OR (cloudbill_offering IS NOT NULL AND cloudbill_charge_type IS NOT NULL AND price_unit IS NOT NULL))");
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE catalog_network_offerings DROP CONSTRAINT catalog_network_offerings_enabled_priced');
        DB::statement('ALTER TABLE catalog_network_offerings ADD CONSTRAINT catalog_network_offerings_enabled_priced CHECK (NOT is_enabled OR term_offering IS NOT NULL
            OR (cloudbill_offering IS NOT NULL AND cloudbill_charge_type IS NOT NULL AND price_unit IS NOT NULL))');
        DB::table('cloud_services')->whereIn('key', ['l2_networks', 'shared_networks'])->delete();
    }
};
