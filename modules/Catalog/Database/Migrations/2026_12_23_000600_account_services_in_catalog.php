<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Account services (docs/ADDONS.md §2): sold to the organization, not to a machine (support plans, managed services),
 * monthly or yearly at a CloudBill price. Services in one group (support plans) replace each other.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE catalog_extras DROP CONSTRAINT catalog_extras_kind_chk');
        DB::statement("ALTER TABLE catalog_extras ADD CONSTRAINT catalog_extras_kind_chk CHECK (kind IN ('public_ipv4','licence','volume','snapshot','addon','service'))");
        Schema::table('catalog_extras', function (Blueprint $table): void {
            $table->string('service_group', 40)->nullable();
        });
    }

    public function down(): void
    {
        DB::table('catalog_extras')->where('kind', 'service')->delete();
        Schema::table('catalog_extras', function (Blueprint $table): void {
            $table->dropColumn('service_group');
        });
        DB::statement('ALTER TABLE catalog_extras DROP CONSTRAINT catalog_extras_kind_chk');
        DB::statement("ALTER TABLE catalog_extras ADD CONSTRAINT catalog_extras_kind_chk CHECK (kind IN ('public_ipv4','licence','volume','snapshot','addon'))");
    }
};
