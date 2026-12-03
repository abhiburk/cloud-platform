<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Images (docs/ADMIN_PLAN.md S3c): one image per OS version (OS family › OS › version), mapped per region to a
 * template (product_offerings, type image), instead of a copy per region. Images with the same name merge into the
 * oldest; each region's template becomes its mapping; machines point to the kept image.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('catalog_images', function (Blueprint $table): void {
            $table->string('os_name', 60)->nullable();   // the OS customers pick first: Ubuntu, Debian, Windows Server
            $table->dropUnique(['region_id', 'provider_template_id']);
        });
        Schema::table('catalog_images', function (Blueprint $table): void {
            $table->uuid('region_id')->nullable()->change();
            $table->string('provider_template_id', 100)->nullable()->change();
        });

        $now = now();
        foreach (DB::table('catalog_images')->orderBy('created_at')->orderBy('id')->get()->groupBy('name') as $name => $rows) {
            $keep = $rows->first();
            if ($keep === null) {
                continue;
            }
            foreach ($rows as $row) {
                if ($row->region_id !== null && $row->provider_template_id !== null) {
                    DB::table('product_offerings')->insertOrIgnore(['id' => (string) Str::uuid7(), 'product_type' => 'image', 'product_id' => $keep->id, 'region_id' => $row->region_id,
                        'offering_id' => $row->provider_template_id, 'details' => json_encode(['name' => $row->name]), 'created_at' => $now, 'updated_at' => $now]);
                }
                if ($row->id !== $keep->id) {
                    DB::table('machines')->where('image_id', $row->id)->update(['image_id' => $keep->id]);
                    DB::table('catalog_images')->where('id', $row->id)->delete();
                }
            }
            // "Ubuntu 24.04 LTS" → OS "Ubuntu", version "24.04 LTS"
            preg_match('/^(.*?)\s+(\d.*)$/', (string) $name, $m);
            DB::table('catalog_images')->where('id', $keep->id)->update(['region_id' => null, 'provider_template_id' => null, 'missing_at' => null,
                'is_enabled' => $rows->contains(fn ($r) => (bool) $r->is_enabled), 'os_name' => $m[1] ?? $name, 'os_version' => $keep->os_version ?? ($m[2] ?? null)]);
        }
        Schema::table('catalog_images', function (Blueprint $table): void {
            $table->unique('name');
        });
    }

    public function down(): void
    {
        // Images stay merged: their regions live in product_offerings.
        Schema::table('catalog_images', function (Blueprint $table): void {
            $table->dropUnique(['name']);
            $table->dropColumn('os_name');
        });
    }
};
