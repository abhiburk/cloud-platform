<?php

declare(strict_types=1);

namespace Modules\Infrastructure\Services;

use InvalidArgumentException;
use Modules\Infrastructure\Contracts\InventoryKind;
use Modules\Infrastructure\Providers\Setting;

/**
 * Every cloud feature the platform implements (docs/ADMIN_PLAN.md §3a), in display order. Adding a feature of a cloud
 * means adding it here and building it once; offering and pricing it is then the tenant's choice.
 */
final class Definitions
{
    public const array CATEGORIES = ['compute' => 'Compute', 'storage' => 'Storage', 'network' => 'Networking', 'security' => 'Security', 'containers' => 'Containers'];

    /** @return array<string, ServiceDefinition> */
    public static function all(): array
    {
        static $all = null;
        if ($all !== null) {
            return $all;
        }
        $gbMonth = ['gb' => 'Per GB stored'];
        $list = [
            // Compute
            new ServiceDefinition('virtual_machines', 'Virtual machines', 'compute', 'Machines from templates, sized by compute plans.', 'plans', providers: ['cloudstack', 'proxmox', 'openstack']),
            new ServiceDefinition('vm_snapshots', 'Machine snapshots', 'compute', 'Point-in-time copies of a machine\'s disks.', 'units', $gbMonth, true, ['virtual_machines'], providers: ['cloudstack', 'proxmox', 'openstack']),
            new ServiceDefinition('custom_templates', 'Custom templates', 'compute', 'Templates customers make from their machines or upload.', 'units', $gbMonth, true, ['virtual_machines'], providers: ['cloudstack', 'openstack']),
            new ServiceDefinition('isos', 'ISO library', 'compute', 'Customers attach the ISOs chosen here (installers, rescue media) to their machines. Free.', 'free', [], false, ['virtual_machines'],
                settings: [new Setting('offered_isos', 'ISOs offered', 'inventory_multi', [], 'The cloud\'s ISOs customers may attach to machines in this region.', inventory: InventoryKind::Isos)]),
            new ServiceDefinition('iso_uploads', 'ISO images', 'compute', 'Customers upload ISOs and boot machines from them.', 'units', $gbMonth, false, ['virtual_machines'], providers: ['cloudstack', 'openstack']),
            new ServiceDefinition('ssh_keys', 'SSH keys', 'compute', 'Keys placed on new machines.', 'free', [], false, ['virtual_machines'], providers: ['cloudstack', 'proxmox', 'openstack']),
            new ServiceDefinition('user_data', 'Start-up scripts (user data)', 'compute', 'cloud-init scripts run on first boot.', 'free', [], false, ['virtual_machines'], providers: ['cloudstack', 'proxmox', 'openstack']),
            new ServiceDefinition('console', 'Web console', 'compute', 'A machine\'s screen in the browser.', 'free', [], false, ['virtual_machines'], providers: ['cloudstack', 'proxmox', 'openstack']),
            new ServiceDefinition('password_reset', 'Password reset', 'compute', 'A new root or administrator password.', 'free', [], false, ['virtual_machines'], providers: ['cloudstack', 'proxmox', 'openstack']),
            new ServiceDefinition('affinity_groups', 'Affinity groups', 'compute', 'Keep machines on the same or on different hosts.', 'free', [], false, ['virtual_machines'], providers: ['cloudstack', 'openstack']),
            // Storage
            new ServiceDefinition('volumes', 'Volumes', 'storage', 'Extra disks, priced by storage class (each class has its disk offering per region: Products → Storage classes).', 'plans', providers: ['cloudstack', 'proxmox', 'openstack', 'ceph']),
            new ServiceDefinition('volume_snapshots', 'Volume snapshots', 'storage', 'Point-in-time copies of a volume.', 'units', $gbMonth, true, ['volumes'], providers: ['cloudstack', 'proxmox', 'openstack']),
            new ServiceDefinition('snapshot_schedules', 'Snapshot schedules', 'storage', 'Snapshots taken hourly, daily, weekly or monthly.', 'free', [], false, ['volume_snapshots']),
            new ServiceDefinition('backups', 'Backups', 'storage', 'Machine backups by backup plan (each plan has its backup offering per region: Products → Backup plans).', 'plans', [], true, ['virtual_machines'], providers: ['cloudstack', 'proxmox', 'openstack']),
            new ServiceDefinition('object_storage', 'Object storage', 'storage', 'S3-compatible buckets.', 'units', $gbMonth, true, providers: ['cloudstack', 'openstack', 'ceph'], settings: [new Setting('object_store', 'Object store', 'inventory', null, '', inventory: InventoryKind::ObjectStorage)], standalone: true),
            // Networking
            new ServiceDefinition('isolated_networks', 'Isolated networks', 'network', 'Isolated networks with their own router, priced by network type (each type has its network offering per region: Products → Network types).', 'plans', [], false, providers: ['cloudstack', 'openstack']),
            new ServiceDefinition('l2_networks', 'L2 networks', 'network', 'Plain layer-2 networks: no router or DHCP, customers address their machines; priced by network type (kind L2).', 'plans', [], false, providers: ['cloudstack']),
            new ServiceDefinition('shared_networks', 'Shared networks', 'network', 'Networks your team created in the cloud for many customers (CloudStack Shared); machines join them, free.', 'free', [], false, providers: ['cloudstack']),
            new ServiceDefinition('vpc', 'VPCs', 'network', 'Virtual private clouds with tiers, priced by VPC type (Products → Network types, kind VPC: each with its VPC offering per region).', 'plans', [], true, settings: [new Setting('tier_network_offering', 'Tier network offering', 'inventory', null, 'Used for the networks (tiers) inside every VPC of this region; internal, customers don\'t pick it.', inventory: InventoryKind::NetworkOfferings)]),
            new ServiceDefinition('vpc_tiers', 'VPC tiers', 'network', 'Networks inside a VPC; free unless you bill them per tier.', 'units', ['tier_hour' => 'Per tier, per hour'], false, ['vpc']),
            new ServiceDefinition('public_ips', 'Public IPv4 addresses', 'network', 'Extra public addresses.', 'units', ['ip_hour' => 'Per address, per hour'], true, providers: ['cloudstack', 'openstack'], settings: [new Setting('mode', 'How an address reaches a machine', 'choice', 'static_nat', '', ['static_nat' => 'Static NAT (one address per machine)', 'port_forwarding' => 'Port forwarding'])]),
            new ServiceDefinition('static_nat', 'Static NAT', 'network', 'A public address straight to one machine.', 'free', [], false, ['public_ips']),
            new ServiceDefinition('port_forwarding', 'Port forwarding', 'network', 'Ports of a public address to machines.', 'free', [], false, ['public_ips']),
            new ServiceDefinition('load_balancers', 'Load balancers', 'network', 'Spread traffic over machines.', 'units', ['lb_hour' => 'Per load balancer, per hour'], true, ['public_ips'], providers: ['cloudstack', 'openstack']),
            new ServiceDefinition('vpn_remote_access', 'Remote-access VPN', 'network', 'People connect into a network.', 'units', ['vpn_hour' => 'Per VPN, per hour'], false, ['isolated_networks']),
            new ServiceDefinition('vpn_site_to_site', 'Site-to-site VPN', 'network', 'A VPC joined to another site.', 'units', ['connection_hour' => 'Per connection, per hour'], true, ['vpc'], providers: ['cloudstack', 'openstack']),
            new ServiceDefinition('ipv6', 'IPv6', 'network', 'IPv6 addresses on networks.', 'free', providers: ['cloudstack', 'openstack']),
            new ServiceDefinition('outbound_traffic', 'Bandwidth', 'network', 'Data machines send to and receive from the internet (metered from the machines\' counters).', 'units', ['gb_out' => 'Outbound, per GB sent', 'gb_in' => 'Inbound, per GB received'], false, providers: ['cloudstack', 'openstack']),
            // Security
            new ServiceDefinition('firewall_rules', 'Firewall rules', 'security', 'Allow traffic to a public address.', 'free', [], false, ['public_ips'], providers: ['cloudstack', 'openstack']),
            new ServiceDefinition('egress_rules', 'Egress rules', 'security', 'Limit traffic leaving a network.', 'free', [], false, ['isolated_networks'], providers: ['cloudstack', 'openstack']),
            new ServiceDefinition('network_acls', 'Network ACLs', 'security', 'Rules between VPC tiers.', 'free', [], false, ['vpc']),
            new ServiceDefinition('security_groups', 'Security groups', 'security', 'Rules per machine group (security-group zones).', 'free', [], false, ['virtual_machines'], providers: ['cloudstack', 'openstack']),
            // Containers
            new ServiceDefinition('kubernetes', 'Kubernetes clusters', 'containers', 'Managed clusters; nodes are billed as machines.', 'units', ['cluster_hour' => 'Per cluster, per hour'], true, ['virtual_machines', 'isolated_networks'], providers: ['cloudstack', 'openstack']),
        ];
        $all = [];
        foreach ($list as $d) {
            $all[$d->key] = $d;
        }

        return $all;
    }

    public static function of(string $key): ServiceDefinition
    {
        return self::all()[$key] ?? throw new InvalidArgumentException("Unknown service {$key}.");
    }

    /** @return array<string, string> key => label of the services a provider has, grouped labels for pickers */
    public static function forProvider(string $provider): array
    {
        $out = [];
        foreach (self::all() as $d) {
            if (in_array($provider, $d->providers, true)) {
                $out[$d->key] = self::CATEGORIES[$d->category].' · '.$d->label;
            }
        }

        return $out;
    }
}
