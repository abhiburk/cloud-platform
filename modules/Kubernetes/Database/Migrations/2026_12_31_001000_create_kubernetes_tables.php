<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Kubernetes clusters (docs/KUBERNETES.md): the versions each connection's cloud runs (staff choose which are offered),
 * customers' clusters, their nodes (control and worker VMs, as the cloud reports them) and what happened to them.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('kubernetes_versions', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('connection_id')->constrained()->cascadeOnDelete();
            $table->string('provider_version_id');
            $table->string('name', 60);
            $table->string('semantic_version', 20);
            $table->unsignedSmallInteger('min_cpu');
            $table->unsignedInteger('min_memory_mb');
            $table->boolean('supports_ha')->default(false);
            $table->boolean('supports_autoscaling')->default(false);
            $table->string('provider_zone_id')->nullable();
            $table->boolean('is_enabled')->default(false);   // offered to customers (staff choose)
            $table->timestampTz('missing_at')->nullable();   // the cloud no longer lists it
            $table->timestampsTz();
            $table->unique(['connection_id', 'provider_version_id']);
        });

        Schema::create('kubernetes_clusters', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('project_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignUuid('region_id')->constrained('catalog_regions');
            $table->string('name', 63);
            $table->string('status', 20);                    // provisioning, running, stopping, stopped, starting, scaling, upgrading, deleting, deleted, failed
            $table->string('pending_operation', 20)->nullable();
            $table->string('provider_cluster_id')->nullable();
            $table->string('provider_job_id')->nullable();
            $table->string('provider_account')->nullable();
            $table->string('provider_project')->nullable();
            $table->foreignUuid('kubernetes_version_id')->constrained('kubernetes_versions');
            $table->foreignUuid('size_id')->constrained('catalog_sizes');   // the node plan
            $table->unsignedSmallInteger('workers');
            $table->unsignedSmallInteger('control_nodes')->default(1);    // 3: HA
            $table->boolean('autoscaling')->default(false);
            $table->unsignedSmallInteger('min_workers')->nullable();
            $table->unsignedSmallInteger('max_workers')->nullable();
            $table->foreignUuid('ssh_key_id')->nullable()->constrained('ssh_keys')->nullOnDelete();
            $table->string('ssh_key_name')->nullable();
            $table->unsignedInteger('node_disk_gb')->nullable();
            $table->string('provider_network_id')->nullable();
            $table->string('provider_public_ip_id')->nullable();
            $table->string('public_ip', 45)->nullable();
            $table->string('endpoint')->nullable();
            $table->string('failure_message', 500)->nullable();
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('ready_at')->nullable();
            $table->timestampTz('deleted_at')->nullable();
            $table->timestampsTz();
            $table->index(['organization_id', 'status']);
        });

        Schema::create('kubernetes_nodes', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('kubernetes_cluster_id')->constrained()->cascadeOnDelete();
            $table->string('provider_vm_id');
            $table->string('name');
            $table->string('role', 10);                      // control, etcd, worker
            $table->string('state', 20);
            $table->string('private_ip', 45)->nullable();
            $table->timestampTz('joined_at');
            $table->timestampTz('removed_at')->nullable();
            $table->timestampsTz();
            $table->unique(['kubernetes_cluster_id', 'provider_vm_id']);
        });

        Schema::create('kubernetes_cluster_events', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('kubernetes_cluster_id')->constrained()->cascadeOnDelete();
            $table->string('action', 20);                    // create, start, stop, scale, autoscale, upgrade, delete
            $table->string('outcome', 12);                   // requested, succeeded, failed
            $table->string('message', 500)->nullable();
            $table->foreignUuid('user_id')->nullable()->constrained()->nullOnDelete();
            $table->timestampTz('created_at');
            $table->index(['kubernetes_cluster_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('kubernetes_cluster_events');
        Schema::dropIfExists('kubernetes_nodes');
        Schema::dropIfExists('kubernetes_clusters');
        Schema::dropIfExists('kubernetes_versions');
    }
};
