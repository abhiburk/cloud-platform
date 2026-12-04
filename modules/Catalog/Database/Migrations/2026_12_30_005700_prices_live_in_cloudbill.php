<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Prices live in CloudBill (CloudBill ADR-0064): a product's price follows from its published offering, not from columns
 * here, so "offered needs a price" can't be a check on these columns any more; the admin enforces it against CloudBill
 * (CloudBillPrice). The old price columns stay (read by nothing, kept so no data is lost); dropping them is a later
 * cleanup.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['catalog_sizes', 'catalog_extras', 'catalog_network_offerings'] as $table) {
            DB::statement("ALTER TABLE {$table} DROP CONSTRAINT IF EXISTS {$table}_enabled_priced");
        }
    }

    public function down(): void
    {
        // NOT VALID: products offered since then (priced in CloudBill only) aren't checked again.
        DB::statement('ALTER TABLE catalog_sizes ADD CONSTRAINT catalog_sizes_enabled_priced CHECK (NOT is_enabled OR term_offering IS NOT NULL OR (cloudbill_offering IS NOT NULL AND cloudbill_charge_type IS NOT NULL AND price_unit IS NOT NULL)) NOT VALID');
        DB::statement('ALTER TABLE catalog_extras ADD CONSTRAINT catalog_extras_enabled_priced CHECK (NOT is_enabled OR term_offering IS NOT NULL OR (cloudbill_offering IS NOT NULL AND cloudbill_charge_type IS NOT NULL AND price_unit IS NOT NULL)) NOT VALID');
        DB::statement("ALTER TABLE catalog_network_offerings ADD CONSTRAINT catalog_network_offerings_enabled_priced CHECK (NOT is_enabled OR kind = 'shared' OR term_offering IS NOT NULL OR (cloudbill_offering IS NOT NULL AND cloudbill_charge_type IS NOT NULL AND price_unit IS NOT NULL)) NOT VALID");
    }
};
