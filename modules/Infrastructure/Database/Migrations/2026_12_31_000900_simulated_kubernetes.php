<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The simulated CloudStack's Kubernetes Service (docs/KUBERNETES.md): versions, clusters, and nodes as its VMs. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sim_kubernetes_versions', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('name');
            $table->string('semantic_version', 20);
            $table->unsignedSmallInteger('min_cpu');
            $table->unsignedInteger('min_memory_mb');
            $table->boolean('supports_ha')->default(true);
            $table->boolean('supports_autoscaling')->default(true);
            $table->string('state', 20)->default('Enabled');
            $table->uuid('zone_id')->nullable();
            $table->timestampsTz();
        });
        Schema::create('sim_kubernetes_clusters', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('account')->nullable();
            $table->string('project_id')->nullable();
            $table->string('name');
            $table->string('state', 20);
            $table->uuid('zone_id');
            $table->uuid('version_id');
            $table->uuid('compute_offering_id');
            $table->unsignedSmallInteger('workers');
            $table->unsignedSmallInteger('control_nodes');
            $table->uuid('network_id')->nullable();
            $table->boolean('own_network')->default(false);
            $table->uuid('public_ip_id')->nullable();
            $table->string('keypair')->nullable();
            $table->unsignedInteger('root_disk_gb')->nullable();
            $table->boolean('autoscaling')->default(false);
            $table->unsignedSmallInteger('min_size')->nullable();
            $table->unsignedSmallInteger('max_size')->nullable();
            $table->timestampsTz();
        });
        Schema::table('sim_virtual_machines', function (Blueprint $table): void {
            $table->uuid('kubernetes_cluster_id')->nullable();
            $table->string('kubernetes_role', 10)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('sim_virtual_machines', function (Blueprint $table): void {
            $table->dropColumn(['kubernetes_cluster_id', 'kubernetes_role']);
        });
        Schema::dropIfExists('sim_kubernetes_clusters');
        Schema::dropIfExists('sim_kubernetes_versions');
    }
};
