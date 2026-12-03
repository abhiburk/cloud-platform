<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Machine add-ons (docs/ADDONS.md): products the cloud doesn't provide (managed backup, a control-panel licence,
 * monitoring), sold per machine at a CloudBill price. Delivered automatically, or set up by staff first.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE catalog_extras DROP CONSTRAINT catalog_extras_kind_chk');
        DB::statement("ALTER TABLE catalog_extras ADD CONSTRAINT catalog_extras_kind_chk CHECK (kind IN ('public_ipv4','licence','volume','snapshot','addon'))");
        Schema::table('catalog_extras', function (Blueprint $table): void {
            $table->string('delivery', 20)->default('automatic');
            $table->string('os_family', 20)->nullable();
            $table->text('details')->nullable();
            $table->integer('sort')->default(0);
        });
        DB::statement("ALTER TABLE catalog_extras ADD CONSTRAINT catalog_extras_delivery_chk CHECK (delivery IN ('automatic','staff'))");
        DB::statement("ALTER TABLE catalog_extras ADD CONSTRAINT catalog_extras_os_family_chk CHECK (os_family IS NULL OR os_family IN ('linux','windows'))");
    }

    public function down(): void
    {
        DB::table('catalog_extras')->where('kind', 'addon')->delete();
        DB::statement('ALTER TABLE catalog_extras DROP CONSTRAINT catalog_extras_delivery_chk');
        DB::statement('ALTER TABLE catalog_extras DROP CONSTRAINT catalog_extras_os_family_chk');
        Schema::table('catalog_extras', function (Blueprint $table): void {
            $table->dropColumn(['delivery', 'os_family', 'details', 'sort']);
        });
        DB::statement('ALTER TABLE catalog_extras DROP CONSTRAINT catalog_extras_kind_chk');
        DB::statement("ALTER TABLE catalog_extras ADD CONSTRAINT catalog_extras_kind_chk CHECK (kind IN ('public_ipv4','licence','volume','snapshot'))");
    }
};
