<?php

declare(strict_types=1);

namespace Modules\Kubernetes\Application;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Modules\Quotas\Application\QuotaRegistry;
use Modules\Quotas\Domain\QuotaResource;
use Modules\Quotas\Domain\QuotaUnit;

/**
 * Kubernetes in the limits (docs/KUBERNETES.md): clusters are a resource of their own (3 per tier to start), and their
 * nodes count as machines, vCPUs and memory with the organization's machines (Compute's counters, extended here).
 */
final class KubernetesQuotas
{
    public static function register(QuotaRegistry $registry): void
    {
        $registry->register(new QuotaResource('kubernetes.clusters', 'Kubernetes clusters', 'Kubernetes clusters', QuotaUnit::Count, 'Containers', true,
            fn (string $org, ?string $project, ?string $region): int => self::live($org, $project, $region)->count(), 60));
        $add = [
            'compute.machines' => static fn (Builder $q): int => (int) $q->sum(DB::raw('kubernetes_clusters.control_nodes + kubernetes_clusters.workers')),
            'compute.vcpus' => static fn (Builder $q): int => (int) $q->sum(DB::raw('(kubernetes_clusters.control_nodes + kubernetes_clusters.workers) * catalog_sizes.cpu')),
            'compute.memory_gb' => static fn (Builder $q): int => (int) $q->sum(DB::raw('(kubernetes_clusters.control_nodes + kubernetes_clusters.workers) * ceil(catalog_sizes.memory_mb / 1024.0)')),
        ];
        foreach ($add as $key => $nodes) {
            if (! $registry->has($key)) {
                continue;
            }
            $machines = $registry->get($key);
            $registry->register(new QuotaResource($machines->key, $machines->label, $machines->noun, $machines->unit, $machines->group, $machines->regional,
                fn (string $org, ?string $project, ?string $region): int => ($machines->counter)($org, $project, $region)
                    + $nodes(self::live($org, $project, $region)->join('catalog_sizes', 'catalog_sizes.id', '=', 'kubernetes_clusters.size_id')), $machines->sort));
        }
    }

    /** Clusters that exist (not deleted or failed), in the organization (and project, and region). */
    public static function live(string $org, ?string $project, ?string $region): Builder
    {
        return DB::table('kubernetes_clusters')->where('kubernetes_clusters.organization_id', $org)->whereNotIn('kubernetes_clusters.status', ['deleted', 'failed'])
            ->when($project !== null, fn (Builder $q) => $q->where('kubernetes_clusters.project_id', $project))
            ->when($region !== null, fn (Builder $q) => $q->where('kubernetes_clusters.region_id', $region));
    }
}
