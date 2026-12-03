<?php

declare(strict_types=1);

namespace Modules\Infrastructure\Domain;

/** The kinds of cloud a region can run on. Only types with a connector can be checked and used. */
enum CloudType: string
{
    case Simulated = 'simulated';
    case CloudStack = 'cloudstack';
    case OpenStack = 'openstack';
    case Proxmox = 'proxmox';

    public function label(): string
    {
        return match ($this) {
            self::Simulated => 'Simulated CloudStack (development)',
            self::CloudStack => 'Apache CloudStack',
            self::OpenStack => 'OpenStack',
            self::Proxmox => 'Proxmox VE',
        };
    }

    /** A connector exists in this release (the others can be recorded, not used yet). */
    public function hasConnector(): bool
    {
        return $this === self::Simulated;
    }

    /** What a region's "place in the cloud" is called on this kind of cloud. */
    public function placeLabel(): string
    {
        return match ($this) {
            self::Simulated, self::CloudStack => 'Zone',
            self::OpenStack => 'Region / availability zone',
            self::Proxmox => 'Cluster',
        };
    }

    /** @return array<string, string> credential fields (key => label) the connection needs */
    public function credentialFields(): array
    {
        return match ($this) {
            self::Simulated => [],
            self::CloudStack => ['api_key' => 'API key', 'secret_key' => 'Secret key'],
            self::OpenStack => ['username' => 'Username', 'password' => 'Password', 'project' => 'Project', 'domain' => 'Domain'],
            self::Proxmox => ['token_id' => 'API token ID', 'token_secret' => 'API token secret'],
        };
    }
}
