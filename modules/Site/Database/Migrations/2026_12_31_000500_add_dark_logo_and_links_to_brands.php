<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Branding additions (docs/PLATFORM_SETTINGS_PLAN.md §8): a logo for dark backgrounds, the website and status page. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('brands', function (Blueprint $table): void {
            $table->string('logo_dark_path')->nullable();
            $table->string('website_url', 500)->nullable();
            $table->string('status_page_url', 500)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('brands', function (Blueprint $table): void {
            $table->dropColumn(['logo_dark_path', 'website_url', 'status_page_url']);
        });
    }
};
