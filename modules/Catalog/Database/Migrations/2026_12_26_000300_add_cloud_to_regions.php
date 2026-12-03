<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Each region runs on one cloud (ADMIN_PLAN §3); its place there (zone, region, cluster) is unique per cloud. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('catalog_regions', function (Blueprint $table): void {
            $table->foreignUuid('cloud_id')->nullable()->constrained('clouds')->restrictOnDelete();
        });
        $first = DB::table('clouds')->orderBy('created_at')->value('id');
        if ($first !== null) {
            DB::table('catalog_regions')->whereNull('cloud_id')->update(['cloud_id' => $first]);
        }
        Schema::table('catalog_regions', function (Blueprint $table): void {
            $table->uuid('cloud_id')->nullable(false)->change();
            $table->dropUnique(['provider_zone_id']);
            $table->unique(['cloud_id', 'provider_zone_id']);
        });
    }

    public function down(): void
    {
        Schema::table('catalog_regions', function (Blueprint $table): void {
            $table->dropUnique(['cloud_id', 'provider_zone_id']);
            $table->unique('provider_zone_id');
            $table->dropConstrainedForeignId('cloud_id');
        });
    }
};
