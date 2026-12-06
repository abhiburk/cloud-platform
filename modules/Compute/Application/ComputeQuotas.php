<?php

declare(strict_types=1);

namespace Modules\Compute\Application;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Modules\Quotas\Application\QuotaRegistry;
use Modules\Quotas\Domain\QuotaResource;
use Modules\Quotas\Domain\QuotaUnit;

/** Compute's limitable resources, counted over machines that exist (not destroyed or failed). */
final class ComputeQuotas
{
    public static function register(QuotaRegistry $registry): void
    {
        $registry->register(new QuotaResource('compute.machines', 'Machines', 'machines', QuotaUnit::Count, 'Compute', true,
            fn (string $org, ?string $project, ?string $region): int => self::live($org, $project, $region)->count()
                + (int) self::groups($org, $project, $region)->sum('autoscale_groups.max_members'), 10));
        $registry->register(new QuotaResource('compute.vcpus', 'vCPUs', 'vCPUs', QuotaUnit::Cores, 'Compute', true,
            fn (string $org, ?string $project, ?string $region): int => (int) self::live($org, $project, $region)->sum('machines.cpu')
                + (int) self::groups($org, $project, $region)->sum(DB::raw('autoscale_groups.max_members * catalog_sizes.cpu')), 20));
        $registry->register(new QuotaResource('compute.memory_gb', 'Memory', 'GB of memory', QuotaUnit::Gigabytes, 'Compute', true,
            fn (string $org, ?string $project, ?string $region): int => (int) self::live($org, $project, $region)->sum(DB::raw('ceil(machines.memory_mb / 1024.0)'))
                + (int) self::groups($org, $project, $region)->sum(DB::raw('autoscale_groups.max_members * ceil(catalog_sizes.memory_mb / 1024.0)')), 30));
        $registry->register(new QuotaResource('compute.autoscale_groups', 'Autoscale groups', 'autoscale groups', QuotaUnit::Count, 'Compute', true,
            fn (string $org, ?string $project, ?string $region): int => self::groups($org, $project, $region)->count(), 40));
    }

    /** Machines that exist, in the organization (and project, and region). */
    public static function live(string $org, ?string $project, ?string $region): Builder
    {
        return DB::table('machines')->where('machines.organization_id', $org)->whereNotIn('machines.status', ['destroyed', 'failed'])
            ->when($project !== null, fn (Builder $q) => $q->where('machines.project_id', $project))
            ->when($region !== null, fn (Builder $q) => $q->where('machines.region_id', $region));
    }

    /** Autoscale groups that exist, with their plan: their members count at the group's maximum (it may grow that far). */
    public static function groups(string $org, ?string $project, ?string $region): Builder
    {
        return DB::table('autoscale_groups')->join('catalog_sizes', 'catalog_sizes.id', '=', 'autoscale_groups.size_id')
            ->where('autoscale_groups.organization_id', $org)->whereNotIn('autoscale_groups.status', ['deleted', 'failed'])
            ->when($project !== null, fn (Builder $q) => $q->where('autoscale_groups.project_id', $project))
            ->when($region !== null, fn (Builder $q) => $q->where('autoscale_groups.region_id', $region));
    }

    /** GB of memory a size takes, as counted against the limit. */
    public static function memoryGb(int $memoryMb): int
    {
        return (int) ceil($memoryMb / 1024);
    }
}
