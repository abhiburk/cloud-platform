<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** One-time services (docs/ADDONS.md §3): a setup, a migration, hours of help, at a CloudBill one_time price. */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE catalog_extras DROP CONSTRAINT catalog_extras_kind_chk');
        DB::statement("ALTER TABLE catalog_extras ADD CONSTRAINT catalog_extras_kind_chk CHECK (kind IN ('public_ipv4','licence','volume','snapshot','addon','service','one_time'))");
    }

    public function down(): void
    {
        DB::table('catalog_extras')->where('kind', 'one_time')->delete();
        DB::statement('ALTER TABLE catalog_extras DROP CONSTRAINT catalog_extras_kind_chk');
        DB::statement("ALTER TABLE catalog_extras ADD CONSTRAINT catalog_extras_kind_chk CHECK (kind IN ('public_ipv4','licence','volume','snapshot','addon','service'))");
    }
};
