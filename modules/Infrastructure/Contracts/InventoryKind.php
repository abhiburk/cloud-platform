<?php

declare(strict_types=1);

namespace Modules\Infrastructure\Contracts;

/** What a connection's inventory lists, read live from the cloud (never hard-coded; docs/ADMIN_PLAN.md §3). */
enum InventoryKind: string
{
    case Regions = 'regions';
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

    public function label(): string
    {
        return match ($this) {
            self::Regions => 'Regions', self::Zones => 'Zones', self::PrimaryStorage => 'Primary storage', self::ObjectStorage => 'Object storage',
            self::Domains => 'Domains', self::ComputeOfferings => 'Compute offerings', self::DiskOfferings => 'Disk offerings',
            self::NetworkOfferings => 'Network offerings', self::VpcOfferings => 'VPC offerings', self::Templates => 'Templates',
            self::Isos => 'ISOs', self::BackupOfferings => 'Backup offerings',
        };
    }
}
