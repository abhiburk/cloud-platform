<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Platform settings (docs/PLATFORM_SETTINGS_PLAN.md §1): one row per setting staff changed from its default (the
 * defaults live in SettingsRegistry). Secrets are stored encrypted.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('platform_settings', function (Blueprint $table): void {
            $table->string('key', 100)->primary();
            $table->jsonb('value');
            $table->foreignUuid('updated_by')->nullable()->constrained('staff')->nullOnDelete();
            $table->timestampTz('updated_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('platform_settings');
    }
};
