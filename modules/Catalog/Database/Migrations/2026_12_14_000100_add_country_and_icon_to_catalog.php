<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** A region's country (ISO 3166-1 alpha-2, for its flag) and an image's icon (uploaded by staff). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('catalog_regions', function (Blueprint $table): void {
            $table->char('country_code', 2)->nullable();
        });
        Schema::table('catalog_images', function (Blueprint $table): void {
            $table->string('icon_path')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('catalog_regions', fn (Blueprint $table) => $table->dropColumn('country_code'));
        Schema::table('catalog_images', fn (Blueprint $table) => $table->dropColumn('icon_path'));
    }
};
