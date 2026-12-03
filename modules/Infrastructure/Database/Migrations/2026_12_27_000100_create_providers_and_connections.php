<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Providers and connections (docs/ADMIN_PLAN.md §3). Providers are the kinds of cloud we have connectors for (seeded);
 * the existing `clouds` become `connections` of the CloudStack provider, with a code, the services they offer, a parent
 * domain, active/inactive, typed and free settings. The simulator is a CloudStack connection in simulator mode.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cloud_providers', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('code', 40)->unique();
            $table->string('name', 100);
            $table->string('description', 500)->nullable();
            $table->string('logo_path')->nullable();
            $table->boolean('is_enabled')->default(false);
            $table->unsignedSmallInteger('sort')->default(0);
            $table->timestampsTz();
        });
        $now = now();
        $providers = [
            ['cloudstack', 'Apache CloudStack', 'Compute, block storage, snapshots, networks, VPCs, public IPs, load balancers, object storage and backups.', true, 1],
            ['proxmox', 'Proxmox VE', 'Virtual machines and storage on Proxmox clusters.', false, 2],
            ['openstack', 'OpenStack', 'Nova, Cinder, Neutron and Swift.', false, 3],
            ['ceph', 'Ceph', 'Object storage (RADOS Gateway, S3 compatible) and block storage.', false, 4],
        ];
        foreach ($providers as [$code, $name, $description, $enabled, $sort]) {
            DB::table('cloud_providers')->insert(['id' => (string) Str::uuid7(), 'code' => $code, 'name' => $name, 'description' => $description,
                'is_enabled' => $enabled, 'sort' => $sort, 'created_at' => $now, 'updated_at' => $now]);
        }
        $cloudstack = DB::table('cloud_providers')->where('code', 'cloudstack')->value('id');

        Schema::rename('clouds', 'connections');
        Schema::table('connections', function (Blueprint $table): void {
            $table->foreignUuid('provider_id')->nullable()->constrained('cloud_providers')->restrictOnDelete();
            $table->string('code', 40)->nullable()->unique();
            $table->string('parent_domain_id', 100)->nullable();
            $table->jsonb('services')->default('[]');
            $table->boolean('is_active')->default(true);
            $table->boolean('simulated')->default(false);
            $table->jsonb('settings')->default('{}');
            $table->jsonb('extra_settings')->default('{}');
        });
        foreach (DB::table('connections')->get() as $c) {
            DB::table('connections')->where('id', $c->id)->update([
                'provider_id' => $cloudstack, 'code' => Str::slug($c->name), 'simulated' => $c->type === 'simulated',
                'parent_domain_id' => $c->type === 'simulated' ? 'sim-domain-root' : null,
                'services' => json_encode(['compute', 'block_storage', 'snapshots', 'networks', 'public_ips']),
            ]);
        }
        Schema::table('connections', function (Blueprint $table): void {
            $table->uuid('provider_id')->nullable(false)->change();
            $table->string('code', 40)->nullable(false)->change();
            $table->dropColumn('type');
        });
        // A region's connection (its compute connection until regions map services to connections, step 2).
        Schema::table('catalog_regions', function (Blueprint $table): void {
            $table->renameColumn('cloud_id', 'connection_id');
        });
    }

    public function down(): void
    {
        Schema::table('catalog_regions', fn (Blueprint $table) => $table->renameColumn('connection_id', 'cloud_id'));
        Schema::table('connections', function (Blueprint $table): void {
            $table->string('type', 20)->default('simulated');
            $table->dropConstrainedForeignId('provider_id');
            $table->dropColumn(['code', 'parent_domain_id', 'services', 'is_active', 'simulated', 'settings', 'extra_settings']);
        });
        Schema::rename('connections', 'clouds');
        Schema::dropIfExists('cloud_providers');
    }
};
