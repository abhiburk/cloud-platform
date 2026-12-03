<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Backup plans (docs/ADMIN_PLAN.md S3d): priced items of kind backup_plan (per GB), mapped per region to a backup
 * offering (product_offerings, type backup_plan). They replace the Backups service's "offerings customers can choose".
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE catalog_extras DROP CONSTRAINT catalog_extras_kind_chk');
        DB::statement("ALTER TABLE catalog_extras ADD CONSTRAINT catalog_extras_kind_chk CHECK (kind IN ('public_ipv4','licence','volume','snapshot','addon','service','one_time','cloud_unit','backup_plan'))");
        foreach (DB::table('region_services')->where('service_key', 'backups')->get(['id', 'settings']) as $row) {
            $settings = json_decode((string) $row->settings, true) ?: [];
            unset($settings['backup_offerings']);
            DB::table('region_services')->where('id', $row->id)->update(['settings' => json_encode((object) $settings)]);
        }
    }

    public function down(): void
    {
        DB::table('product_offerings')->where('product_type', 'backup_plan')->delete();
        DB::table('catalog_extras')->where('kind', 'backup_plan')->delete();
        DB::statement('ALTER TABLE catalog_extras DROP CONSTRAINT catalog_extras_kind_chk');
        DB::statement("ALTER TABLE catalog_extras ADD CONSTRAINT catalog_extras_kind_chk CHECK (kind IN ('public_ipv4','licence','volume','snapshot','addon','service','one_time','cloud_unit'))");
    }
};
