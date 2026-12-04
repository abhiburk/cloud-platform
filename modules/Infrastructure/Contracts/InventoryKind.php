<?php

declare(strict_types=1);

namespace Modules\Infrastructure\Contracts;

/** What a connection's inventory lists, read live from the cloud (never hard-coded; docs/ADMIN_PLAN.md §3). */
enum InventoryKind: string
{
    case Zones = 'zones';
    case PrimaryStorage = 'primary_storage';
    case ObjectStorage = 'object_storage';
    case Domains = 'domains';
    case ComputeOfferings = 'compute_offerings';
    case DiskOfferings = 'disk_offerings';
    case NetworkOfferings = 'network_offerings';
    case VpcOfferings = 'vpc_offerings';
    case Templates = 'templates';
    case Isos = 'isos';
    case BackupOfferings = 'backup_offerings';
    /** Networks staff created as CloudStack "Shared" (shared by many accounts; docs/NETWORKING.md). */
    case SharedNetworks = 'shared_networks';
    /** The machine settings the cloud lets be changed (CloudStack's VM detail options: rootDiskController, nicAdapter…). */
    case VmSettings = 'vm_settings';

    public function label(): string
    {
        return match ($this) {
            self::Zones => 'Zones', self::PrimaryStorage => 'Primary storage', self::ObjectStorage => 'Object storage',
            self::Domains => 'Domains', self::ComputeOfferings => 'Compute offerings', self::DiskOfferings => 'Disk offerings',
            self::NetworkOfferings => 'Network offerings', self::VpcOfferings => 'VPC offerings', self::Templates => 'Templates',
            self::Isos => 'ISOs', self::BackupOfferings => 'Backup offerings', self::SharedNetworks => 'Shared networks', self::VmSettings => 'VM settings',
        };
    }
}
