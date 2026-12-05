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
            fn (string $org, ?string $project, ?string $region): int => self::live($org, $project, $region)->count(), 10));
        $registry->register(new QuotaResource('compute.vcpus', 'vCPUs', 'vCPUs', QuotaUnit::Cores, 'Compute', true,
            fn (string $org, ?string $project, ?string $region): int => (int) self::live($org, $project, $region)->sum('machines.cpu'), 20));
        $registry->register(new QuotaResource('compute.memory_gb', 'Memory', 'GB of memory', QuotaUnit::Gigabytes, 'Compute', true,
            fn (string $org, ?string $project, ?string $region): int => (int) self::live($org, $project, $region)->sum(DB::raw('ceil(machines.memory_mb / 1024.0)')), 30));
    }

    /** Machines that exist, in the organization (and project, and region). */
    public static function live(string $org, ?string $project, ?string $region): Builder
    {
        return DB::table('machines')->where('machines.organization_id', $org)->whereNotIn('machines.status', ['destroyed', 'failed'])
            ->when($project !== null, fn (Builder $q) => $q->where('machines.project_id', $project))
            ->when($region !== null, fn (Builder $q) => $q->where('machines.region_id', $region));
    }

    /** GB of memory a size takes, as counted against the limit. */
    public static function memoryGb(int $memoryMb): int
    {
        return (int) ceil($memoryMb / 1024);
    }
}
