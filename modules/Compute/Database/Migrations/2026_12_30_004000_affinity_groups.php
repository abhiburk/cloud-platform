<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Affinity groups (as CloudStack's): a project's machines in a region kept on different hosts (anti-affinity) or on the
 * same one (affinity), strictly or when possible. Made in the cloud account or project of their project.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('affinity_groups', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->restrictOnDelete();
            $table->foreignUuid('project_id')->constrained('projects')->restrictOnDelete();
            $table->foreignUuid('region_id')->constrained('catalog_regions')->restrictOnDelete();
            $table->string('name', 60);
            $table->string('type', 40);   // host anti-affinity | host affinity | non-strict host anti-affinity | non-strict host affinity
            $table->string('description', 300)->nullable();
            $table->string('status', 12);   // creating | ready | deleting | deleted | failed
            $table->string('provider_group_id', 100)->nullable();
            $table->string('provider_account', 100)->nullable();
            $table->string('provider_project', 100)->nullable();
            $table->string('provider_job_id', 100)->nullable();
            $table->string('failure_message', 500)->nullable();
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();
        });
        Schema::create('machine_affinity_groups', function (Blueprint $table): void {
            $table->foreignUuid('machine_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('affinity_group_id')->constrained('affinity_groups')->cascadeOnDelete();
            $table->primary(['machine_id', 'affinity_group_id']);
        });
        Schema::table('machines', function (Blueprint $table): void {
            $table->jsonb('pending_affinity')->nullable();   // the group ids an affinity change is setting
        });
        Schema::create('sim_affinity_groups', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('name', 60);
            $table->string('type', 40);
            $table->string('account', 100)->nullable();
            $table->uuid('project_id')->nullable();
            $table->string('state', 12);
            $table->timestampsTz();
        });
        Schema::create('sim_vm_affinity_groups', function (Blueprint $table): void {
            $table->uuid('virtual_machine_id');
            $table->uuid('affinity_group_id');
            $table->primary(['virtual_machine_id', 'affinity_group_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sim_vm_affinity_groups');
        Schema::dropIfExists('sim_affinity_groups');
        Schema::table('machines', function (Blueprint $table): void {
            $table->dropColumn('pending_affinity');
        });
        Schema::dropIfExists('machine_affinity_groups');
        Schema::dropIfExists('affinity_groups');
    }
};
