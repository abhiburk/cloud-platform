<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Cloud services (docs/ADMIN_PLAN.md §3a): the tenant's choices per service (offered or not, name, description) and
 * per billable unit (free, or billed at a price kept in Options and licences: `extra_id`). Today's public IPv4 and
 * snapshot prices carry over; connections' service ticks move to the service catalogue's keys.
 */
return new class extends Migration
{
    /** The catalogue at the time of this migration (key => billable units), in display order. */
    private const array SERVICES = [
        'virtual_machines' => [], 'vm_snapshots' => ['gb'], 'custom_templates' => ['gb'], 'iso_uploads' => ['gb'], 'ssh_keys' => [], 'user_data' => [], 'console' => [],
        'password_reset' => [], 'affinity_groups' => [], 'volumes' => [], 'volume_snapshots' => ['gb'], 'snapshot_schedules' => [], 'backups' => ['gb'], 'object_storage' => ['gb'],
        'isolated_networks' => ['network_hour'], 'vpc' => ['vpc_hour'], 'vpc_tiers' => [], 'public_ips' => ['ip_hour'], 'static_nat' => [], 'port_forwarding' => [],
        'load_balancers' => ['lb_hour'], 'vpn_remote_access' => ['vpn_hour'], 'vpn_site_to_site' => ['connection_hour'], 'ipv6' => [], 'outbound_traffic' => ['gb_out'],
        'firewall_rules' => [], 'egress_rules' => [], 'network_acls' => [], 'security_groups' => [], 'kubernetes' => ['cluster_hour'],
    ];

    /** What customers can already do today: offered from the start. */
    private const array IN_USE = ['virtual_machines', 'vm_snapshots', 'ssh_keys', 'user_data', 'password_reset', 'volumes', 'volume_snapshots', 'isolated_networks', 'public_ips'];

    /** Connections' former coarse services → the catalogue's. */
    private const array OLD = [
        'compute' => ['virtual_machines', 'vm_snapshots', 'custom_templates', 'iso_uploads', 'ssh_keys', 'user_data', 'console', 'password_reset', 'affinity_groups', 'security_groups'],
        'block_storage' => ['volumes'], 'snapshots' => ['volume_snapshots', 'snapshot_schedules', 'vm_snapshots'], 'backups' => ['backups'],
        'networks' => ['isolated_networks', 'egress_rules', 'vpn_remote_access', 'ipv6', 'outbound_traffic'], 'vpc' => ['vpc', 'vpc_tiers', 'network_acls', 'vpn_site_to_site'],
        'public_ips' => ['public_ips', 'static_nat', 'port_forwarding', 'firewall_rules'], 'load_balancers' => ['load_balancers'], 'object_storage' => ['object_storage'],
    ];

    public function up(): void
    {
        DB::statement('ALTER TABLE catalog_extras DROP CONSTRAINT catalog_extras_kind_chk');
        DB::statement("ALTER TABLE catalog_extras ADD CONSTRAINT catalog_extras_kind_chk CHECK (kind IN ('public_ipv4','licence','volume','snapshot','addon','service','one_time','cloud_unit'))");

        Schema::create('cloud_services', function (Blueprint $table): void {
            $table->string('key', 40)->primary();
            $table->boolean('is_enabled')->default(false);
            $table->string('name', 100)->nullable();
            $table->string('description', 500)->nullable();
            $table->unsignedSmallInteger('sort')->default(0);
            $table->timestampsTz();
        });
        Schema::create('cloud_service_charges', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('service_key', 40);
            $table->foreign('service_key')->references('key')->on('cloud_services')->cascadeOnDelete();
            $table->string('unit', 40);
            // Null: free. Else the priced item (Options and licences) whose CloudBill price bills this unit.
            $table->foreignUuid('extra_id')->nullable()->constrained('catalog_extras')->restrictOnDelete();
            $table->timestampsTz();
            $table->unique(['service_key', 'unit']);
        });

        $now = now();
        $ip = DB::table('catalog_extras')->where('kind', 'public_ipv4')->value('id');
        $snapshot = DB::table('catalog_extras')->where('kind', 'snapshot')->value('id');
        $sort = 0;
        foreach (self::SERVICES as $key => $units) {
            DB::table('cloud_services')->insert(['key' => $key, 'is_enabled' => in_array($key, self::IN_USE, true), 'sort' => ++$sort, 'created_at' => $now, 'updated_at' => $now]);
            foreach ($units as $unit) {
                $extra = match ("{$key}.{$unit}") {
                    'public_ips.ip_hour' => $ip, 'vm_snapshots.gb', 'volume_snapshots.gb' => $snapshot, default => null
                };
                DB::table('cloud_service_charges')->insert(['id' => (string) Str::uuid7(), 'service_key' => $key, 'unit' => $unit, 'extra_id' => $extra, 'created_at' => $now, 'updated_at' => $now]);
            }
        }

        foreach (DB::table('connections')->get(['id', 'services', 'settings']) as $c) {
            $old = (array) json_decode((string) $c->services, true);
            $new = array_values(array_unique(array_merge(...array_map(static fn (string $k): array => self::OLD[$k] ?? (isset(self::SERVICES[$k]) ? [$k] : []), $old ?: ['compute']))));
            if (in_array('virtual_machines', $new, true) && in_array('isolated_networks', $new, true)) {
                $new[] = 'kubernetes';
            }
            // Choices that belong to a service now (ADMIN_PLAN §3a), or are dropped (hypervisor: the template's; user data always by POST).
            $settings = array_diff_key((array) json_decode((string) $c->settings, true), array_flip(['hypervisor', 'userdata_post', 'public_ip_mode', 'default_network_offering']));
            DB::table('connections')->where('id', $c->id)->update(['services' => json_encode($new), 'settings' => json_encode((object) $settings)]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('cloud_service_charges');
        Schema::dropIfExists('cloud_services');
        DB::table('catalog_extras')->where('kind', 'cloud_unit')->delete();
        DB::statement('ALTER TABLE catalog_extras DROP CONSTRAINT catalog_extras_kind_chk');
        DB::statement("ALTER TABLE catalog_extras ADD CONSTRAINT catalog_extras_kind_chk CHECK (kind IN ('public_ipv4','licence','volume','snapshot','addon','service','one_time'))");
    }
};
