<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * App-level quotas (docs/QUOTAS.md), independent of the cloud provider: tiers of limits per resource (optionally per
 * region), an organization's tier and staff overrides, a project's own caps, customers' requests for more, and the
 * usage notices sent. Existing limits are copied in: organization overrides from compute_limits, project caps from the
 * projects table (those old columns stay, unused, until a later clean-up).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('quota_tiers', function (Blueprint $t): void {
            $t->uuid('id')->primary();
            $t->string('code', 40)->unique();
            $t->string('name', 80);
            $t->string('description', 300)->nullable();
            $t->boolean('is_default')->default(false);      // new organizations start here
            $t->foreignUuid('upgrades_to_id')->nullable();   // where an organization on it moves once billing is ready
            $t->unsignedSmallInteger('sort')->default(0);
            $t->timestampsTz();
        });
        Schema::table('quota_tiers', fn (Blueprint $t) => $t->foreign('upgrades_to_id')->references('id')->on('quota_tiers')->nullOnDelete());
        DB::statement('CREATE UNIQUE INDEX quota_tiers_one_default ON quota_tiers (is_default) WHERE is_default');

        Schema::create('quota_tier_limits', function (Blueprint $t): void {
            $t->uuid('id')->primary();
            $t->foreignUuid('quota_tier_id')->constrained()->cascadeOnDelete();
            $t->string('resource', 60);
            $t->foreignUuid('region_id')->nullable()->constrained('catalog_regions')->cascadeOnDelete();   // null: all regions together
            $t->unsignedBigInteger('limit');
            $t->timestampsTz();
            $t->unique(['quota_tier_id', 'resource', 'region_id'])->nullsNotDistinct();
        });

        Schema::create('organization_quota_tiers', function (Blueprint $t): void {
            $t->foreignUuid('organization_id')->primary()->constrained()->cascadeOnDelete();
            $t->foreignUuid('quota_tier_id')->constrained()->restrictOnDelete();
            $t->timestampsTz();
        });

        Schema::create('quota_overrides', function (Blueprint $t): void {
            $t->uuid('id')->primary();
            $t->foreignUuid('organization_id')->constrained()->cascadeOnDelete();
            $t->string('resource', 60);
            $t->foreignUuid('region_id')->nullable()->constrained('catalog_regions')->cascadeOnDelete();
            $t->unsignedBigInteger('limit');
            $t->string('note', 300)->nullable();
            $t->timestampsTz();
            $t->unique(['organization_id', 'resource', 'region_id'])->nullsNotDistinct();
        });

        Schema::create('project_quotas', function (Blueprint $t): void {
            $t->uuid('id')->primary();
            $t->foreignUuid('project_id')->constrained()->cascadeOnDelete();
            $t->string('resource', 60);
            $t->unsignedBigInteger('limit');
            $t->timestampsTz();
            $t->unique(['project_id', 'resource']);
        });

        Schema::create('quota_requests', function (Blueprint $t): void {
            $t->uuid('id')->primary();
            $t->foreignUuid('organization_id')->constrained()->cascadeOnDelete();
            $t->foreignUuid('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $t->string('resource', 60);
            $t->foreignUuid('region_id')->nullable()->constrained('catalog_regions')->cascadeOnDelete();
            $t->unsignedBigInteger('current_limit')->nullable();
            $t->unsignedBigInteger('requested_limit');
            $t->string('reason', 1000);
            $t->string('status', 20)->default('pending');   // pending, approved, declined, withdrawn
            $t->string('decision_note', 500)->nullable();
            $t->string('decided_by', 120)->nullable();
            $t->timestampTz('decided_at')->nullable();
            $t->timestampsTz();
            $t->index(['status', 'created_at']);
        });
        // One open request per organization, resource and region.
        DB::statement("CREATE UNIQUE INDEX quota_requests_one_pending ON quota_requests (organization_id, resource, coalesce(region_id, '00000000-0000-0000-0000-000000000000'::uuid)) WHERE status = 'pending'");

        Schema::create('quota_alerts', function (Blueprint $t): void {
            $t->uuid('id')->primary();
            $t->foreignUuid('organization_id')->constrained()->cascadeOnDelete();
            $t->string('resource', 60);
            $t->unsignedSmallInteger('level');   // 80 or 100 (% of the limit)
            $t->timestampTz('sent_at');
            $t->unique(['organization_id', 'resource', 'level']);
        });

        $this->seed();
    }

    public function down(): void
    {
        foreach (['quota_alerts', 'quota_requests', 'project_quotas', 'quota_overrides', 'organization_quota_tiers', 'quota_tier_limits', 'quota_tiers'] as $table) {
            Schema::dropIfExists($table);
        }
    }

    /** Starter for new organizations until billing is ready; Standard (today's limits) for everyone existing. */
    private function seed(): void
    {
        $now = now();
        $standardLimits = ['compute.machines' => (int) config('platform.compute.max_machines', 10), 'compute.vcpus' => (int) config('platform.compute.max_vcpus', 20),
            'compute.memory_gb' => 80, 'storage.disk_gb' => (int) config('platform.compute.max_volume_gb', 2000), 'storage.volumes' => 20, 'storage.snapshots' => 20,
            'storage.snapshot_gb' => 2000, 'network.networks' => (int) config('platform.compute.max_networks', 5), 'network.public_ipv4' => 10];
        $tiers = [
            'standard' => ['Standard', 'Verified organizations with billing set up.', $standardLimits, 2],
            'starter' => ['Starter', 'New organizations, until billing is ready.', ['compute.machines' => 3, 'compute.vcpus' => 6, 'compute.memory_gb' => 12, 'storage.disk_gb' => 200,
                'storage.volumes' => 5, 'storage.snapshots' => 5, 'storage.snapshot_gb' => 200, 'network.networks' => 2, 'network.public_ipv4' => 2], 1],
            'business' => ['Business', 'Larger customers, assigned by staff.', ['compute.machines' => 50, 'compute.vcpus' => 200, 'compute.memory_gb' => 800, 'storage.disk_gb' => 20000,
                'storage.volumes' => 100, 'storage.snapshots' => 100, 'storage.snapshot_gb' => 20000, 'network.networks' => 20, 'network.public_ipv4' => 50], 3],
        ];
        $ids = [];
        foreach ($tiers as $code => [$name, $description, $limits, $sort]) {
            $ids[$code] = (string) Str::uuid7();
            DB::table('quota_tiers')->insert(['id' => $ids[$code], 'code' => $code, 'name' => $name, 'description' => $description, 'is_default' => $code === 'starter',
                'sort' => $sort, 'created_at' => $now, 'updated_at' => $now]);
            foreach ($limits as $resource => $limit) {
                DB::table('quota_tier_limits')->insert(['id' => (string) Str::uuid7(), 'quota_tier_id' => $ids[$code], 'resource' => $resource, 'limit' => $limit, 'created_at' => $now, 'updated_at' => $now]);
            }
        }
        DB::table('quota_tiers')->where('code', 'starter')->update(['upgrades_to_id' => $ids['standard']]);

        // Everyone already here keeps today's limits.
        foreach (DB::table('organizations')->pluck('id') as $organization) {
            DB::table('organization_quota_tiers')->insert(['organization_id' => $organization, 'quota_tier_id' => $ids['standard'], 'created_at' => $now, 'updated_at' => $now]);
        }
        $columns = ['max_machines' => 'compute.machines', 'max_vcpus' => 'compute.vcpus', 'max_volume_gb' => 'storage.disk_gb', 'max_networks' => 'network.networks'];
        if (Schema::hasTable('compute_limits')) {
            foreach (DB::table('compute_limits')->get() as $row) {
                foreach ($columns as $column => $resource) {
                    if (isset($row->{$column}) && (int) $row->{$column} !== ($standardLimits[$resource] ?? null)) {
                        DB::table('quota_overrides')->insert(['id' => (string) Str::uuid7(), 'organization_id' => $row->organization_id, 'resource' => $resource,
                            'limit' => (int) $row->{$column}, 'note' => 'Carried over from the earlier limits', 'created_at' => $now, 'updated_at' => $now]);
                    }
                }
            }
        }
        foreach (DB::table('projects')->get(['id', ...array_keys($columns)]) as $project) {
            foreach ($columns as $column => $resource) {
                if ($project->{$column} !== null) {
                    DB::table('project_quotas')->insert(['id' => (string) Str::uuid7(), 'project_id' => $project->id, 'resource' => $resource, 'limit' => (int) $project->{$column},
                        'created_at' => $now, 'updated_at' => $now]);
                }
            }
        }
    }
};
