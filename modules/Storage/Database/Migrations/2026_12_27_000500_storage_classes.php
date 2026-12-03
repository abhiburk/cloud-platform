<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Storage classes (docs/ADMIN_PLAN.md S3b): each block storage item (catalog_extras kind "volume") is a class the
 * customer picks (SSD, HDD…), mapped per region to a disk offering (product_offerings, type storage_class). The
 * region's "Disk offering for volumes" setting becomes the mapping of today's class; regions of simulated clouds
 * without one use the simulator's SSD offering. Volumes remember their class.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('volumes', function (Blueprint $table): void {
            $table->foreignUuid('storage_class_id')->nullable()->constrained('catalog_extras')->restrictOnDelete();
        });
        $class = DB::table('catalog_extras')->where('kind', 'volume')->orderBy('sort')->value('id');
        if ($class === null) {
            return;
        }
        DB::table('volumes')->update(['storage_class_id' => $class]);

        $now = now();
        $map = static function (string $region, string $offering) use ($class, $now): void {
            DB::table('product_offerings')->insertOrIgnore(['id' => (string) Str::uuid7(), 'product_type' => 'storage_class', 'product_id' => $class, 'region_id' => $region,
                'offering_id' => $offering, 'details' => '{}', 'created_at' => $now, 'updated_at' => $now]);
        };
        foreach (DB::table('region_services')->where('service_key', 'volumes')->get(['id', 'region_id', 'settings']) as $row) {
            $settings = json_decode((string) $row->settings, true) ?: [];
            if (filled($settings['disk_offering'] ?? null)) {
                $map($row->region_id, (string) $settings['disk_offering']);
            }
            unset($settings['disk_offering']);
            DB::table('region_services')->where('id', $row->id)->update(['settings' => json_encode((object) $settings)]);
        }
        $simulated = DB::table('catalog_regions')->join('connections', 'connections.id', '=', 'catalog_regions.connection_id')->where('connections.simulated', true)->pluck('catalog_regions.id');
        foreach ($simulated as $region) {
            $map($region, 'do-ssd');
        }
    }

    public function down(): void
    {
        DB::table('product_offerings')->where('product_type', 'storage_class')->delete();
        Schema::table('volumes', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('storage_class_id');
        });
    }
};
