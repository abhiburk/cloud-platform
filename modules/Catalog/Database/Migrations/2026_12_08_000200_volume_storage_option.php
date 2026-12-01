<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Block storage is sold like the other options: per GB (quantity = the volume's size), hourly or for a fixed term. */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE catalog_extras DROP CONSTRAINT catalog_extras_kind_chk');
        DB::statement("ALTER TABLE catalog_extras ADD CONSTRAINT catalog_extras_kind_chk CHECK (kind IN ('public_ipv4','licence','volume'))");
        DB::statement('ALTER TABLE catalog_extras DROP CONSTRAINT catalog_extras_quantity_basis_chk');
        DB::statement("ALTER TABLE catalog_extras ADD CONSTRAINT catalog_extras_quantity_basis_chk CHECK (quantity_basis IN ('machine','vcpu','gb'))");
        DB::table('catalog_extras')->insert(['id' => (string) Str::uuid7(), 'code' => 'block_storage_ssd', 'kind' => 'volume', 'quantity_basis' => 'gb',
            'name' => 'SSD block storage', 'description' => 'Extra disks you attach to machines.', 'created_at' => now(), 'updated_at' => now()]);
    }

    public function down(): void
    {
        DB::table('catalog_extras')->where('code', 'block_storage_ssd')->delete();
        DB::statement('ALTER TABLE catalog_extras DROP CONSTRAINT catalog_extras_quantity_basis_chk');
        DB::statement("ALTER TABLE catalog_extras ADD CONSTRAINT catalog_extras_quantity_basis_chk CHECK (quantity_basis IN ('machine','vcpu'))");
        DB::statement('ALTER TABLE catalog_extras DROP CONSTRAINT catalog_extras_kind_chk');
        DB::statement("ALTER TABLE catalog_extras ADD CONSTRAINT catalog_extras_kind_chk CHECK (kind IN ('public_ipv4','licence'))");
    }
};
