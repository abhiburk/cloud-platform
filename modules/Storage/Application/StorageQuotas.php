<?php

declare(strict_types=1);

namespace Modules\Storage\Application;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Modules\Compute\Application\ComputeQuotas;
use Modules\Quotas\Application\QuotaRegistry;
use Modules\Quotas\Domain\QuotaResource;
use Modules\Quotas\Domain\QuotaUnit;

/**
 * Storage's limitable resources. Disk storage is boot disks and volumes together; a machine still being built has no
 * volume rows yet, so the disks it ordered count from its order.
 */
final class StorageQuotas
{
    public static function register(QuotaRegistry $registry): void
    {
        $registry->register(new QuotaResource('storage.disk_gb', 'Disk storage', 'GB of disk storage', QuotaUnit::Gigabytes, 'Storage', true,
            fn (string $org, ?string $project, ?string $region): int => (int) self::volumes($org, $project, $region)->sum('size_gb')
                + self::building($org, $project, $region)->sum(fn (\stdClass $m): int => (int) $m->boot_disk_gb + array_sum(self::extras($m))), 40));
        $registry->register(new QuotaResource('storage.volumes', 'Volumes', 'volumes', QuotaUnit::Count, 'Storage', true,
            fn (string $org, ?string $project, ?string $region): int => self::volumes($org, $project, $region)->where('kind', 'data')->count()
                + self::building($org, $project, $region)->sum(fn (\stdClass $m): int => count(self::extras($m))), 50));
        $registry->register(new QuotaResource('storage.snapshots', 'Snapshots', 'snapshots', QuotaUnit::Count, 'Storage', true,
            fn (string $org, ?string $project, ?string $region): int => self::snapshots($org, $project, $region)->count(), 60));
        $registry->register(new QuotaResource('storage.snapshot_gb', 'Snapshot storage', 'GB of snapshots', QuotaUnit::Gigabytes, 'Storage', true,
            fn (string $org, ?string $project, ?string $region): int => (int) self::snapshots($org, $project, $region)->sum('snapshots.size_gb'), 70));
    }

    private static function volumes(string $org, ?string $project, ?string $region): Builder
    {
        return DB::table('volumes')->where('organization_id', $org)->whereNotIn('status', ['deleted', 'failed'])
            ->when($project !== null, fn (Builder $q) => $q->where('project_id', $project))
            ->when($region !== null, fn (Builder $q) => $q->where('region_id', $region));
    }

    /** @return Collection<int, \stdClass> machines being built, whose disks are not volumes yet */
    private static function building(string $org, ?string $project, ?string $region): Collection
    {
        return ComputeQuotas::live($org, $project, $region)->where('machines.status', 'provisioning')->get(['machines.boot_disk_gb', 'machines.extra_volumes']);
    }

    /** @return list<int> */
    private static function extras(\stdClass $machine): array
    {
        $extras = is_string($machine->extra_volumes) ? json_decode($machine->extra_volumes, true) : null;

        return is_array($extras) ? array_values(array_map('intval', $extras)) : [];
    }

    /** Snapshots that exist; their region is their volume's or machine's. */
    private static function snapshots(string $org, ?string $project, ?string $region): Builder
    {
        return DB::table('snapshots')->where('snapshots.organization_id', $org)->whereNotIn('snapshots.status', ['deleted', 'failed'])
            ->when($project !== null, fn (Builder $q) => $q->where('snapshots.project_id', $project))
            ->when($region !== null, fn (Builder $q) => $q->leftJoin('volumes', 'volumes.id', '=', 'snapshots.volume_id')->leftJoin('machines', 'machines.id', '=', 'snapshots.machine_id')
                ->whereRaw('coalesce(volumes.region_id, machines.region_id) = ?', [$region]));
    }
}
