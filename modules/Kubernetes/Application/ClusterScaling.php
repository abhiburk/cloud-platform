<?php

declare(strict_types=1);

namespace Modules\Kubernetes\Application;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Billing\Application\Ordering;
use Modules\Billing\Domain\BillingProfile;
use Modules\Catalog\Domain\Size;
use Modules\Infrastructure\Contracts\AsyncJob;
use Modules\Infrastructure\Contracts\ProviderError;
use Modules\Kubernetes\Domain\ClusterStatus;
use Modules\Kubernetes\Domain\KubernetesCluster;
use Modules\Kubernetes\Domain\KubernetesClusterEvent;
use Modules\Kubernetes\Domain\KubernetesNode;
use Modules\Kubernetes\Domain\KubernetesVersion;
use Modules\Organizations\Domain\Organization;
use Modules\Quotas\Application\Quotas;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * Changing a running cluster (docs/KUBERNETES.md; CloudStack scaleKubernetesCluster and upgradeKubernetesCluster):
 * workers up or down (chosen nodes first), another node plan, autoscaling on (with min/max) or off, a newer version.
 * Name, HA and the SSH key are fixed at create (CloudStack can't change them). More nodes are checked against limits.
 */
final readonly class ClusterScaling
{
    public function __construct(private ClusterSync $sync, private Quotas $quotas, private KubernetesBilling $billing, private Ordering $ordering) {}

    /** @param  list<string>  $removeNodeIds  portal node ids, removed first when going down */
    public function scale(KubernetesCluster $cluster, ?int $workers, ?string $sizeId, array $removeNodeIds, User $user): KubernetesCluster
    {
        $cluster = $this->ready($cluster);
        if ($cluster->autoscaling && $workers !== null) {
            throw ValidationException::withMessages(['workers' => 'Autoscaling sets the workers: turn it off to choose them yourself.']);
        }
        $size = $sizeId === null || $sizeId === $cluster->size_id ? null : (Size::query()->offered()->where('is_custom', false)->find($sizeId)
            ?? throw ValidationException::withMessages(['size_id' => 'Choose one of the offered fixed plans.']));
        $offering = $size?->offeringIn($cluster->region_id);
        if ($size !== null && $offering === null) {
            throw ValidationException::withMessages(['size_id' => "{$size->name} is not available in this cluster's region."]);
        }
        if ($size !== null && ($size->cpu < $cluster->version->min_cpu || $size->memory_mb < $cluster->version->min_memory_mb)) {
            throw ValidationException::withMessages(['size_id' => "Kubernetes {$cluster->version->name} needs at least {$cluster->version->min_cpu} vCPU and ".(int) ceil($cluster->version->min_memory_mb / 1024).' GB per node.']);
        }
        $remove = KubernetesNode::query()->where('kubernetes_cluster_id', $cluster->id)->whereNull('removed_at')->where('role', 'worker')->whereIn('id', $removeNodeIds)->pluck('provider_vm_id')->all();
        if (count($remove) !== count($removeNodeIds)) {
            throw ValidationException::withMessages(['remove_node_ids' => 'Only this cluster\'s worker nodes can be removed.']);
        }
        $target = $workers ?? ($remove === [] ? $cluster->workers : $cluster->workers - count($remove));
        if ($target < 1 || $target > Clusters::MAX_WORKERS) {
            throw ValidationException::withMessages(['workers' => 'Keep 1 to '.Clusters::MAX_WORKERS.' worker nodes.']);
        }
        if ($target === $cluster->workers && $size === null && $remove === []) {
            throw ValidationException::withMessages(['workers' => 'Nothing to change.']);
        }
        $this->checkLimits($cluster, $target, $size ?? $cluster->size);
        $profile = BillingProfile::query()->where('organization_id', $cluster->organization_id)->firstOrFail();
        $prices = $this->billing->prices($profile, $size ?? $cluster->size, $cluster->region_id, $cluster->node_disk_gb ?? 0);
        $this->ordering->check($profile, KubernetesBilling::parts($prices, $cluster->control_nodes + $target, $cluster->node_disk_gb ?? 0), null);

        return $this->run($cluster, 'scale', $user, fn () => $this->sync->cloud($cluster)->scaleKubernetesCluster((string) $cluster->provider_cluster_id,
            $target === $cluster->workers && $remove === [] ? null : $target, $offering?->offering_id, array_values(array_map('strval', $remove))),
            $size === null ? [] : ['size_id' => $size->id, 'node_price_reference' => $prices['node']->toArray()]);
    }

    public function autoscale(KubernetesCluster $cluster, bool $enabled, ?int $min, ?int $max, User $user): KubernetesCluster
    {
        $cluster = $this->ready($cluster);
        [$on, $min, $max] = app(Clusters::class)->autoscaling($cluster->version, $enabled, $min, $max, max((int) $min, min($cluster->workers, (int) ($max ?? $cluster->workers))));
        if ($on) {
            $this->checkLimits($cluster, (int) $max, $cluster->size);   // the autoscaler may grow it to the maximum
        }

        return $this->run($cluster, 'autoscale', $user, fn () => $this->sync->cloud($cluster)->scaleKubernetesCluster((string) $cluster->provider_cluster_id, null, null, [], $on, $min, $max),
            ['autoscaling' => $on, 'min_workers' => $min, 'max_workers' => $max]);
    }

    public function upgrade(KubernetesCluster $cluster, string $versionId, User $user): KubernetesCluster
    {
        $cluster = $this->ready($cluster);
        $version = collect($this->upgrades($cluster))->firstWhere('id', $versionId)
            ?? throw ValidationException::withMessages(['kubernetes_version_id' => 'Choose a newer version offered for this cluster.']);

        return $this->run($cluster, 'upgrade', $user, fn () => $this->sync->cloud($cluster)->upgradeKubernetesCluster((string) $cluster->provider_cluster_id, $version->provider_version_id),
            ['kubernetes_version_id' => $version->id]);
    }

    /** @return list<KubernetesVersion> offered versions newer than the cluster's, in its cloud and region */
    public function upgrades(KubernetesCluster $cluster): array
    {
        return array_values(KubernetesVersion::query()->offered()->where('connection_id', $cluster->version->connection_id)
            ->where(fn ($q) => $q->whereNull('provider_zone_id')->orWhere('provider_zone_id', $cluster->region->provider_zone_id))->get()
            ->filter(fn (KubernetesVersion $v): bool => version_compare($v->semantic_version, $cluster->version->semantic_version, '>'))
            ->sortBy('semantic_version', SORT_NATURAL)->values()->all());
    }

    private function ready(KubernetesCluster $cluster): KubernetesCluster
    {
        $cluster = $this->sync->refresh($cluster)->load(['version', 'size', 'region']);
        if ($cluster->status !== ClusterStatus::Running || $cluster->provider_job_id !== null) {
            throw new ConflictHttpException("The cluster is {$cluster->status->value}: it changes only while running and idle.");
        }

        return $cluster;
    }

    private function checkLimits(KubernetesCluster $cluster, int $workers, Size $size): void
    {
        DB::transaction(function () use ($cluster, $workers, $size): void {
            Organization::query()->whereKey($cluster->organization_id)->lockForUpdate()->first();
            $nodesNow = $cluster->control_nodes + $cluster->workers;
            $nodesThen = $cluster->control_nodes + $workers;
            $this->quotas->check($cluster->organization_id, $cluster->project_id, $cluster->region_id, [
                'compute.machines' => $nodesThen - $nodesNow,
                'compute.vcpus' => $nodesThen * $size->cpu - $nodesNow * $cluster->size->cpu,
                'compute.memory_gb' => $nodesThen * (int) ceil($size->memory_mb / 1024) - $nodesNow * (int) ceil($cluster->size->memory_mb / 1024),
            ], 'workers');
        });
    }

    /**
     * @param  callable(): AsyncJob  $start
     * @param  array<string, mixed>  $apply  recorded now (the cloud confirms them on the next sync)
     */
    private function run(KubernetesCluster $cluster, string $action, User $user, callable $start, array $apply): KubernetesCluster
    {
        try {
            $job = $start();
        } catch (ProviderError $error) {
            throw new ConflictHttpException($error->getMessage());
        }
        $cluster->forceFill([...$apply, 'status' => $action === 'upgrade' ? ClusterStatus::Upgrading : ClusterStatus::Scaling, 'pending_operation' => $action, 'provider_job_id' => $job->id])->save();
        KubernetesClusterEvent::record($cluster, $action, 'requested', null, $user->id);

        return $cluster;
    }
}
