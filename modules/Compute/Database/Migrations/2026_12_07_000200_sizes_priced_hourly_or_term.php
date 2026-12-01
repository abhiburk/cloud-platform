<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** A size can be offered with an hourly price, a fixed-term offering, or both. */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE catalog_sizes DROP CONSTRAINT catalog_sizes_enabled_priced');
        DB::statement('ALTER TABLE catalog_sizes ADD CONSTRAINT catalog_sizes_enabled_priced CHECK (NOT is_enabled OR term_offering IS NOT NULL
            OR (cloudbill_offering IS NOT NULL AND cloudbill_charge_type IS NOT NULL AND price_unit IS NOT NULL))');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE catalog_sizes DROP CONSTRAINT catalog_sizes_enabled_priced');
        DB::statement('ALTER TABLE catalog_sizes ADD CONSTRAINT catalog_sizes_enabled_priced CHECK (NOT is_enabled OR (cloudbill_offering IS NOT NULL AND cloudbill_charge_type IS NOT NULL AND price_unit IS NOT NULL))');
    }
};
