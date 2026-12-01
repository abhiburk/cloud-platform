<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Options follow the machine's billing like sizes do: an hourly usage price (cloudbill_* columns) and a fixed-term
 * offering (monthly / annual). A licence can be priced per vCPU: it is then billed with quantity = the machine's vCPUs.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('catalog_extras', function (Blueprint $table): void {
            $table->string('term_offering', 100)->nullable();
            $table->string('quantity_basis', 20)->default('machine');
        });
        DB::statement("ALTER TABLE catalog_extras ADD CONSTRAINT catalog_extras_quantity_basis_chk CHECK (quantity_basis IN ('machine','vcpu'))");
        DB::statement('ALTER TABLE catalog_extras DROP CONSTRAINT catalog_extras_enabled_priced');
        DB::statement('ALTER TABLE catalog_extras ADD CONSTRAINT catalog_extras_enabled_priced CHECK (NOT is_enabled OR term_offering IS NOT NULL
            OR (cloudbill_offering IS NOT NULL AND cloudbill_charge_type IS NOT NULL AND price_unit IS NOT NULL))');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE catalog_extras DROP CONSTRAINT catalog_extras_enabled_priced');
        DB::statement('ALTER TABLE catalog_extras ADD CONSTRAINT catalog_extras_enabled_priced CHECK (NOT is_enabled OR (cloudbill_offering IS NOT NULL AND cloudbill_charge_type IS NOT NULL AND price_unit IS NOT NULL))');
        Schema::table('catalog_extras', function (Blueprint $table): void {
            $table->dropColumn(['term_offering', 'quantity_basis']);
        });
    }
};
