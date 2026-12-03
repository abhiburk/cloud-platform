<?php

declare(strict_types=1);

namespace Modules\Infrastructure\Providers;

use InvalidArgumentException;
use Modules\Infrastructure\Contracts\InventoryKind;
use Modules\Infrastructure\Services\Definitions as ServiceCatalog;

/** The providers this release knows (one definition per connector; adding a provider means adding one here). */
final class Definitions
{
    public static function of(string $code): ProviderDefinition
    {
        return match ($code) {
            'cloudstack' => new ProviderDefinition(
                services: ServiceCatalog::forProvider('cloudstack'),
                credentials: ['api_key' => 'API key', 'secret_key' => 'Secret key'],
                requiresParentDomain: true,
                placeLabel: 'Zone',
                settings: [
                    new Setting('volume_disk_offering', 'Disk offering for volumes', 'inventory', null, 'A custom-size disk offering; volumes are created with it at the size the customer asks.', inventory: InventoryKind::DiskOfferings),
                    new Setting('expunge_on_delete', 'Expunge machines when deleted', 'boolean', true, 'Off: deleted machines stay recoverable in CloudStack until its own expunge delay.'),
                    new Setting('template_filter', 'Templates to list', 'choice', 'executable', 'Which templates the inventory shows.',
                        ['featured' => 'Featured', 'executable' => 'Executable (usable by the domain)', 'community' => 'Community', 'self' => 'Own']),
                    new Setting('api_timeout', 'API timeout (seconds)', 'number', 30),
                    new Setting('job_poll_seconds', 'Job check interval (seconds)', 'number', 5),
                ],
                hasConnector: true,
            ),
            'proxmox' => new ProviderDefinition(ServiceCatalog::forProvider('proxmox'),
                ['token_id' => 'API token ID', 'token_secret' => 'API token secret'], false, 'Cluster', [], false),
            'openstack' => new ProviderDefinition(ServiceCatalog::forProvider('openstack'),
                ['username' => 'Username', 'password' => 'Password', 'project' => 'Project', 'domain' => 'Domain'], false, 'Region / availability zone', [], false),
            'ceph' => new ProviderDefinition(ServiceCatalog::forProvider('ceph'),
                ['access_key' => 'Access key', 'secret_key' => 'Secret key'], false, 'Cluster', [], false),
            default => throw new InvalidArgumentException("Unknown provider {$code}."),
        };
    }
}
