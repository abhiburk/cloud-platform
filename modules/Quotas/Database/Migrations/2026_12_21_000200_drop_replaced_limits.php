<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The limits quotas replaced (docs/QUOTAS.md): an organization's own limits (compute_limits) and a project's
 * (projects.max_*), copied into quota_overrides and project_quotas by 2026_12_21_000100 and unused since.
 * Rolling back recreates them empty: the values live on in the quota tables.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::dropIfExists('compute_limits');
        Schema::table('projects', fn (Blueprint $t) => $t->dropColumn(['max_machines', 'max_vcpus', 'max_volume_gb', 'max_networks']));
    }

    public function down(): void
    {
        Schema::create('compute_limits', function (Blueprint $t): void {
            $t->foreignUuid('organization_id')->primary()->constrained()->cascadeOnDelete();
            $t->unsignedInteger('max_machines');
            $t->unsignedInteger('max_vcpus');
            $t->unsignedInteger('max_volume_gb')->nullable();
            $t->unsignedInteger('max_networks')->nullable();
            $t->timestampsTz();
        });
        Schema::table('projects', function (Blueprint $t): void {
            $t->unsignedInteger('max_machines')->nullable();
            $t->unsignedInteger('max_vcpus')->nullable();
            $t->unsignedInteger('max_volume_gb')->nullable();
            $t->unsignedInteger('max_networks')->nullable();
        });
    }
};
