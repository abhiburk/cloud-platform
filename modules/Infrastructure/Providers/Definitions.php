<?php

declare(strict_types=1);

namespace Modules\Infrastructure\Providers;

use InvalidArgumentException;
use Modules\Infrastructure\Contracts\InventoryKind;

/** The providers this release knows (one definition per connector; adding a provider means adding one here). */
final class Definitions
{
    public static function of(string $code): ProviderDefinition
    {
        return match ($code) {
            'cloudstack' => new ProviderDefinition(
                services: ['compute' => 'Compute (virtual machines)', 'block_storage' => 'Block storage (volumes)', 'snapshots' => 'Snapshots',
                    'backups' => 'Backups', 'networks' => 'Isolated networks', 'vpc' => 'VPCs', 'public_ips' => 'Public IPs and firewall',
                    'load_balancers' => 'Load balancers', 'object_storage' => 'Object storage'],
                credentials: ['api_key' => 'API key', 'secret_key' => 'Secret key'],
                requiresParentDomain: true,
                placeLabel: 'Zone',
                settings: [
                    new Setting('default_network_offering', 'Default network offering', 'inventory', null, 'Used for a customer\'s first network in a zone.', inventory: InventoryKind::NetworkOfferings),
                    new Setting('volume_disk_offering', 'Disk offering for volumes', 'inventory', null, 'A custom-size disk offering; volumes are created with it at the size the customer asks.', inventory: InventoryKind::DiskOfferings),
                    new Setting('expunge_on_delete', 'Expunge machines when deleted', 'boolean', true, 'Off: deleted machines stay recoverable in CloudStack until its own expunge delay.'),
                    new Setting('hypervisor', 'Hypervisor', 'choice', '', 'Leave on "From the template" unless the zone mixes hypervisors.', ['' => 'From the template', 'KVM' => 'KVM', 'XenServer' => 'XenServer', 'VMware' => 'VMware', 'Simulator' => 'Simulator']),
                    new Setting('template_filter', 'Templates to list', 'choice', 'executable', 'Which templates the inventory shows.',
                        ['featured' => 'Featured', 'executable' => 'Executable (usable by the domain)', 'community' => 'Community', 'self' => 'Own']),
                    new Setting('userdata_post', 'Send user data with POST', 'boolean', true, 'Needed for cloud-init scripts over 2 KB.'),
                    new Setting('public_ip_mode', 'Public IP handling', 'choice', 'static_nat', 'How a machine\'s public IPv4 is attached.',
                        ['static_nat' => 'Static NAT (one IP per machine)', 'port_forwarding' => 'Port forwarding']),
                    new Setting('api_timeout', 'API timeout (seconds)', 'number', 30),
                    new Setting('job_poll_seconds', 'Job check interval (seconds)', 'number', 5),
                ],
                hasConnector: true,
            ),
            'proxmox' => new ProviderDefinition(['compute' => 'Compute (virtual machines)', 'block_storage' => 'Block storage', 'snapshots' => 'Snapshots', 'backups' => 'Backups'],
                ['token_id' => 'API token ID', 'token_secret' => 'API token secret'], false, 'Cluster', [], false),
            'openstack' => new ProviderDefinition(['compute' => 'Compute (Nova)', 'block_storage' => 'Block storage (Cinder)', 'snapshots' => 'Snapshots', 'networks' => 'Networks (Neutron)',
                'public_ips' => 'Floating IPs', 'load_balancers' => 'Load balancers (Octavia)', 'object_storage' => 'Object storage (Swift)'],
                ['username' => 'Username', 'password' => 'Password', 'project' => 'Project', 'domain' => 'Domain'], false, 'Region / availability zone', [], false),
            'ceph' => new ProviderDefinition(['object_storage' => 'Object storage (RADOS Gateway)', 'block_storage' => 'Block storage (RBD)'],
                ['access_key' => 'Access key', 'secret_key' => 'Secret key'], false, 'Cluster', [], false),
            default => throw new InvalidArgumentException("Unknown provider {$code}."),
        };
    }
}
