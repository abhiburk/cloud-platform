<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/** Autoscale groups and the machines they made (docs/MACHINE_AUTOSCALING.md); 3 groups per tier to start. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('autoscale_groups', function (Blueprint $t): void {
            $t->uuid('id')->primary();
            $t->foreignUuid('organization_id')->constrained('organizations')->cascadeOnDelete();
            $t->foreignUuid('project_id')->nullable()->constrained('projects')->nullOnDelete();
            $t->foreignUuid('region_id')->constrained('catalog_regions');
            $t->foreignUuid('network_id')->constrained('networks');
            $t->foreignUuid('public_ip_id')->constrained('public_ips');
            $t->foreignUuid('load_balancer_id')->nullable()->constrained('load_balancers')->nullOnDelete();
            $t->string('name', 63);
            $t->string('status', 20);                     // creating | active | paused | updating | deleting | deleted | failed
            $t->string('pending_operation', 20)->nullable();
            $t->string('provider_group_id')->nullable();
            $t->string('provider_account')->nullable();
            $t->string('provider_project')->nullable();
            $t->foreignUuid('size_id')->constrained('catalog_sizes');
            $t->foreignUuid('image_id')->constrained('catalog_images');
            $t->foreignUuid('ssh_key_id')->nullable()->constrained('ssh_keys')->nullOnDelete();
            $t->string('ssh_key_name')->nullable();
            $t->unsignedInteger('boot_disk_gb')->nullable();   // null: the plan's own disk
            $t->unsignedSmallInteger('min_members');
            $t->unsignedSmallInteger('max_members');
            $t->string('scale_up_metric', 10);             // cpu | memory
            $t->unsignedSmallInteger('scale_up_threshold');
            $t->unsignedSmallInteger('scale_up_minutes');
            $t->string('scale_down_metric', 10);
            $t->unsignedSmallInteger('scale_down_threshold');
            $t->unsignedSmallInteger('scale_down_minutes');
            $t->jsonb('price_reference')->nullable();       // each member, as a machine on the plan
            $t->jsonb('disk_price_reference')->nullable();  // each member's boot disk (per GB); null: in the plan
            $t->string('failure_message', 500)->nullable();
            $t->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestampTz('ready_at')->nullable();
            $t->timestampTz('deleted_at')->nullable();
            $t->timestampsTz();
            $t->index(['organization_id', 'status']);
        });
        DB::statement("CREATE UNIQUE INDEX autoscale_groups_live_name_unique ON autoscale_groups (organization_id, name) WHERE status NOT IN ('deleted', 'failed')");
        Schema::create('autoscale_members', function (Blueprint $t): void {
            $t->uuid('id')->primary();
            $t->foreignUuid('autoscale_group_id')->constrained('autoscale_groups')->cascadeOnDelete();
            $t->string('provider_vm_id');
            $t->string('name');
            $t->string('state', 20);
            $t->string('private_ip')->nullable();
            $t->timestampTz('joined_at');
            $t->timestampTz('removed_at')->nullable();
            $t->timestampTz('billed_at')->nullable();
            $t->timestampTz('billing_ended_at')->nullable();
            $t->timestampsTz();
            $t->index(['autoscale_group_id', 'removed_at']);
        });
        foreach (DB::table('quota_tiers')->pluck('id') as $tier) {
            DB::table('quota_tier_limits')->insertOrIgnore(['id' => (string) Str::uuid7(), 'quota_tier_id' => $tier, 'resource' => 'compute.autoscale_groups', 'region_id' => null,
                'limit' => 3, 'created_at' => now(), 'updated_at' => now()]);
        }
    }

    public function down(): void
    {
        DB::table('quota_tier_limits')->where('resource', 'compute.autoscale_groups')->delete();
        Schema::dropIfExists('autoscale_members');
        Schema::dropIfExists('autoscale_groups');
    }
};
