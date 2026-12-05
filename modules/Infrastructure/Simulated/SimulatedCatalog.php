<?php

declare(strict_types=1);

namespace Modules\Infrastructure\Simulated;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Str;

/** Seeds the simulator's zones, templates and compute offerings (idempotent; matched by code / name). */
final readonly class SimulatedCatalog
{
    private const array ZONES = [['in-mum-1', 'Mumbai 1', '103.21.58.'], ['in-pnq-1', 'Pune 1', '103.21.60.']];

    private const array TEMPLATES = [['Ubuntu 24.04 LTS', 'linux', 10], ['Debian 12', 'linux', 10], ['Rocky Linux 9', 'linux', 10], ['Windows Server 2022', 'windows', 40]];

    /** Legacy sizes with a boot disk included (machines made before 2026-12), then CPU + memory only (the boot disk is chosen at deploy). */
    private const array OFFERINGS = [['starter', 'Starter', 1, 2048, 40], ['basic', 'Basic', 2, 4096, 40], ['standard', 'Standard', 4, 8192, 80], ['performance', 'Performance', 8, 16384, 160], ['memory', 'Memory', 8, 32768, 200],
        ['c1-2', 'Starter', 1, 2048, 0], ['c2-4', 'Basic', 2, 4096, 0], ['c4-8', 'Standard', 4, 8192, 0], ['c8-16', 'Performance', 8, 16384, 0], ['m8-32', 'Memory', 8, 32768, 0]];

    /** CloudStack-style network offerings: the default isolated one, and one that denies outbound traffic by default. */
    private const array NETWORK_OFFERINGS = [
        ['isolated-standard', 'Standard network', 'Private network with a router. Outbound internet allowed; inbound only through public IPs and firewall rules.', true],
        ['isolated-locked', 'Locked-down network', 'Same, but outbound traffic is blocked unless an outbound rule allows it. For databases and back ends.', false],
        ['l2-standard', 'L2 network', 'A plain layer-2 segment: no router or DHCP; you set your machines\' addresses.', true],
    ];

    private const array SERVICES = ['Dhcp', 'Dns', 'SourceNat', 'StaticNat', 'PortForwarding', 'Firewall'];

    public function __construct(private ConnectionInterface $db) {}

    public function seed(): void
    {
        $now = now();
        // Kubernetes (docs/KUBERNETES.md): one version, as QA has (2 vCPU and 2 GB per node).
        if (! $this->db->table('sim_kubernetes_versions')->where('semantic_version', '1.26.0')->exists()) {
            $this->db->table('sim_kubernetes_versions')->insert(['id' => (string) Str::uuid7(), 'name' => '1.26.0', 'semantic_version' => '1.26.0', 'min_cpu' => 2, 'min_memory_mb' => 2048,
                'created_at' => $now, 'updated_at' => $now]);
        }
        foreach (self::ZONES as [$code, $name, $prefix]) {
            $zoneId = $this->db->table('sim_zones')->where('code', $code)->value('id');
            if ($zoneId === null) {
                $zoneId = (string) Str::uuid7();
                $this->db->table('sim_zones')->insert(['id' => $zoneId, 'code' => $code, 'name' => $name, 'public_ip_prefix' => $prefix, 'created_at' => $now, 'updated_at' => $now]);
            }
            foreach (self::TEMPLATES as [$template, $os, $disk]) {
                if (! $this->db->table('sim_templates')->where('zone_id', $zoneId)->where('name', $template)->exists()) {
                    $this->db->table('sim_templates')->insert(['id' => (string) Str::uuid7(), 'zone_id' => $zoneId, 'name' => $template, 'os_family' => $os, 'min_disk_gb' => $disk, 'created_at' => $now, 'updated_at' => $now]);
                }
            }
        }
        foreach (self::NETWORK_OFFERINGS as [$code, $name, $description, $egress]) {
            if (! $this->db->table('sim_network_offerings')->where('code', $code)->exists()) {
                $l2 = str_starts_with($code, 'l2-');
                $this->db->table('sim_network_offerings')->insert(['id' => (string) Str::uuid7(), 'code' => $code, 'name' => $name, 'description' => $description, 'guest_type' => $l2 ? 'L2' : 'Isolated',
                    'services' => json_encode($l2 ? [] : self::SERVICES), 'egress_default_allow' => $egress, 'created_at' => $now, 'updated_at' => $now]);
            }
        }
        // Each zone has one shared network staff created (CloudStack guest type Shared): machines of any customer join it.
        $offering = $this->db->table('sim_network_offerings')->where('code', 'isolated-standard')->value('id');
        foreach ($this->db->table('sim_zones')->orderBy('code')->pluck('id')->values() as $i => $zoneId) {
            if (! $this->db->table('sim_networks')->where('zone_id', $zoneId)->where('guest_type', 'Shared')->exists()) {
                $this->db->table('sim_networks')->insert(['id' => (string) Str::uuid7(), 'zone_id' => $zoneId, 'offering_id' => $offering, 'guest_type' => 'Shared', 'name' => 'Shared public',
                    'cidr' => '100.64.'.($i + 1).'.0/24', 'gateway' => '100.64.'.($i + 1).'.1', 'state' => 'Implemented', 'created_at' => $now, 'updated_at' => $now]);
            }
        }
        foreach (self::OFFERINGS as [$code, $name, $cpu, $memory, $disk]) {
            if (! $this->db->table('sim_compute_offerings')->where('code', $code)->exists()) {
                $this->db->table('sim_compute_offerings')->insert(['id' => (string) Str::uuid7(), 'code' => $code, 'name' => $name, 'cpu' => $cpu, 'memory_mb' => $memory, 'disk_gb' => $disk, 'created_at' => $now, 'updated_at' => $now]);
            }
        }
    }
}
