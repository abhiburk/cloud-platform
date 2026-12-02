<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Volume snapshots are sold per GB-hour (quantity = the volume's size when taken); staff link the CloudBill price. */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE catalog_extras DROP CONSTRAINT catalog_extras_kind_chk');
        DB::statement("ALTER TABLE catalog_extras ADD CONSTRAINT catalog_extras_kind_chk CHECK (kind IN ('public_ipv4','licence','volume','snapshot'))");
        DB::table('catalog_extras')->insert(['id' => (string) Str::uuid7(), 'code' => 'volume_snapshot', 'kind' => 'snapshot', 'quantity_basis' => 'gb',
            'name' => 'Volume snapshots', 'description' => 'Point-in-time copies of volumes, kept until deleted.', 'created_at' => now(), 'updated_at' => now()]);
    }

    public function down(): void
    {
        DB::table('catalog_extras')->where('code', 'volume_snapshot')->delete();
        DB::statement('ALTER TABLE catalog_extras DROP CONSTRAINT catalog_extras_kind_chk');
        DB::statement("ALTER TABLE catalog_extras ADD CONSTRAINT catalog_extras_kind_chk CHECK (kind IN ('public_ipv4','licence','volume'))");
    }
};
