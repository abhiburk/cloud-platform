<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Image names were unique across all images, from before customers had their own templates (same table): a customer's
 * template named like a catalog image blocked importing it, two customers couldn't share a template name, and a deleted
 * template's name couldn't be used again. Now unique only within the public catalog; customers' names are checked per
 * project among live templates (PrivateImages).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('catalog_images', fn ($t) => $t->dropUnique('catalog_images_name_unique'));
        DB::statement('CREATE UNIQUE INDEX catalog_images_public_name_unique ON catalog_images (name) WHERE organization_id IS NULL');
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS catalog_images_public_name_unique');
        Schema::table('catalog_images', fn ($t) => $t->unique('name'));
    }
};
