<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Per-project limits (docs/OPEN_ITEMS.md #7d), set by owners and admins within the organization's; null: none of its own. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('projects', function (Blueprint $table): void {
            $table->unsignedInteger('max_machines')->nullable();
            $table->unsignedInteger('max_vcpus')->nullable();
            $table->unsignedInteger('max_volume_gb')->nullable();
            $table->unsignedInteger('max_networks')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('projects', fn (Blueprint $table) => $table->dropColumn(['max_machines', 'max_vcpus', 'max_volume_gb', 'max_networks']));
    }
};
