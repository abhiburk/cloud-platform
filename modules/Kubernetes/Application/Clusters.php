<?php

declare(strict_types=1);

namespace Modules\Kubernetes\Application;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Billing\Application\Ordering;
use Modules\Billing\Domain\BillingProfile;
use Modules\Catalog\Domain\CloudService;
use Modules\Catalog\Domain\Region;
use Modules\Catalog\Domain\Size;
use Modules\Compute\Domain\SshKey;
use Modules\Infrastructure\Application\Background;
use Modules\Infrastructure\Application\Connections;
use Modules\Infrastructure\Contracts\CreateKubernetesCluster;
use Modules\Infrastructure\Contracts\ProviderError;
use Modules\Kubernetes\Domain\ClusterStatus;
use Modules\Kubernetes\Domain\KubernetesCluster;
use Modules\Kubernetes\Domain\KubernetesClusterEvent;
use Modules\Kubernetes\Domain\KubernetesVersion;
use Modules\Organizations\Domain\Organization;
use Modules\Quotas\Application\Quotas;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Throwable;

/**
 * Customers' Kubernetes clusters (docs/KUBERNETES.md): create (checked against the offered versions, plans and limits,
 * made in the organization's own cloud account in the background), start, stop and delete. ClusterSync follows the
 * cloud's jobs; scaling, autoscaling and upgrades are ClusterScaling's.
 */
final readonly class Clusters
{
    public const int MAX_WORKERS = 50;

    public function __construct(private Connections $connections, private Quotas $quotas, private ClusterSync $sync, private KubernetesBilling $billing, private Ordering $ordering) {}

    /**
     * @param  array{name: string, region_id: string, kubernetes_version_id: string, size_id: string, workers: int, ha: bool, autoscaling?: bool,
     *     min_workers?: int|null, max_workers?: int|null, ssh_key_id?: string|null, node_disk_gb?: int|null, project_id: string}  $input
     */
    public function create(Organization $organization, User $user, array $input): KubernetesCluster
    {
        if (! CloudService::offered('kubernetes')) {
            throw ValidationException::withMessages(['region_id' => 'Kubernetes clusters are not offered.']);
        }
        $region = Region::query()->offered()->find($input['region_id']) ?? throw ValidationException::withMessages(['region_id' => 'Choose one of the offered regions.']);
        $connectionId = $this->connections->connectionId($region->id, 'kubernetes');
        $version = KubernetesVersion::query()->offered()->where('connection_id', $connectionId)->find($input['kubernetes_version_id'])
            ?? throw ValidationException::withMessages(['kubernetes_version_id' => 'Choose one of the Kubernetes versions offered in this region.']);
        if ($version->provider_zone_id !== null && $version->provider_zone_id !== $region->provider_zone_id) {
            throw ValidationException::withMessages(['kubernetes_version_id' => "Kubernetes {$version->name} is not available in {$region->name}."]);
        }
        $size = Size::query()->offered()->find($input['size_id']) ?? throw ValidationException::withMessages(['size_id' => 'Choose one of the offered plans.']);
        $offering = $size->offeringIn($region->id) ?? throw ValidationException::withMessages(['size_id' => "{$size->name} is not available in {$region->name}."]);
        if ($size->is_custom || $offering->isCustom()) {
            // CloudStack's Kubernetes service refuses custom (dynamic) compute offerings for nodes.
            throw ValidationException::withMessages(['size_id' => "{$size->name} can't be used for Kubernetes nodes in {$region->name}. Choose another plan."]);
        }
        if ($size->cpu < $version->min_cpu || $size->memory_mb < $version->min_memory_mb) {
            throw ValidationException::withMessages(['size_id' => "Kubernetes {$version->name} needs at least {$version->min_cpu} vCPU and ".(int) ceil($version->min_memory_mb / 1024).' GB of memory per node.']);
        }
        $workers = (int) $input['workers'];
        if ($workers < 1 || $workers > self::MAX_WORKERS) {
            throw ValidationException::withMessages(['workers' => 'Choose 1 to '.self::MAX_WORKERS.' worker nodes.']);
        }
        if ($input['ha'] && ! $version->supports_ha) {
            throw ValidationException::withMessages(['ha' => "Kubernetes {$version->name} doesn't support HA in this cloud."]);
        }
        [$autoscaling, $min, $max] = $this->autoscaling($version, (bool) ($input['autoscaling'] ?? false), $input['min_workers'] ?? null, $input['max_workers'] ?? null, $workers);
        $key = ($input['ssh_key_id'] ?? null) === null ? null : (SshKey::query()->where('organization_id', $organization->id)
            ->where(fn ($q) => $q->whereNull('project_id')->orWhere('project_id', $input['project_id']))->find($input['ssh_key_id'])
            ?? throw ValidationException::withMessages(['ssh_key_id' => 'Choose one of the SSH keys of this project or the whole organization.']));
        $controlNodes = $input['ha'] ? 3 : 1;
        // Billed hourly: the fee, each node as a machine on the plan, its disk (plans without one) and the IP.
        $diskGb = $size->disk_gb > 0 ? null : (int) ($input['node_disk_gb'] ?? KubernetesBilling::DEFAULT_NODE_DISK_GB);
        $profile = BillingProfile::query()->where('organization_id', $organization->id)->firstOrFail();
        $prices = $this->billing->prices($profile, $size, $region->id, $diskGb ?? 0);
        $this->ordering->check($profile, KubernetesBilling::parts($prices, $controlNodes + $workers, $diskGb ?? 0), null);

        $cluster = DB::transaction(function () use ($organization, $user, $input, $region, $version, $size, $workers, $controlNodes, $autoscaling, $min, $max, $key, $diskGb, $prices): KubernetesCluster {
            Organization::query()->whereKey($organization->id)->lockForUpdate()->first();   // one order at a time, so two can't pass the limits together
            $nodes = $controlNodes + $workers;
            $this->quotas->check($organization->id, $input['project_id'], $region->id, ['kubernetes.clusters' => 1], 'name');
            $this->quotas->check($organization->id, $input['project_id'], $region->id,
                ['compute.machines' => $nodes, 'compute.vcpus' => $nodes * $size->cpu, 'compute.memory_gb' => $nodes * (int) ceil($size->memory_mb / 1024)], 'workers');
            if (KubernetesCluster::query()->where('organization_id', $organization->id)->where('name', $input['name'])->whereNotIn('status', ['deleted', 'failed'])->exists()) {
                throw ValidationException::withMessages(['name' => 'You already have a cluster with this name.']);
            }
            $cluster = KubernetesCluster::query()->create(['organization_id' => $organization->id, 'project_id' => $input['project_id'], 'region_id' => $region->id, 'name' => $input['name'],
                'status' => ClusterStatus::Provisioning, 'pending_operation' => 'create', 'kubernetes_version_id' => $version->id, 'size_id' => $size->id, 'workers' => $workers,
                'control_nodes' => $controlNodes, 'autoscaling' => $autoscaling, 'min_workers' => $min, 'max_workers' => $max, 'ssh_key_id' => $key?->id, 'ssh_key_name' => $key?->name,
                'node_disk_gb' => $diskGb, 'created_by' => $user->id, 'price_reference' => $prices['fee']?->toArray(), 'node_price_reference' => $prices['node']->toArray(),
                'disk_price_reference' => $prices['disk']?->toArray(), 'ip_price_reference' => $prices['ip']?->toArray()]);
            KubernetesClusterEvent::record($cluster, 'create', 'requested', null, $user->id);

            return $cluster;
        });

        // Made after the response: the organization's cloud account may be made first. It shows as a task until then.
        Background::run(function () use ($cluster, $region, $version, $offering, $key, $autoscaling, $min, $max): void {
            try {
                $cloud = $this->connections->forOrganization($region->id, 'kubernetes', $cluster->organization_id, $cluster->project_id);
                $job = $cloud->createKubernetesCluster(new CreateKubernetesCluster($cluster->name, $region->provider_zone_id, $version->provider_version_id,
                    (string) $offering->offering_id, $cluster->workers, $cluster->control_nodes, $key?->public_key, null, $cluster->node_disk_gb));
                $cluster->forceFill(['provider_cluster_id' => $job->resourceId, 'provider_job_id' => $job->id,
                    'provider_account' => $this->connections->accountOf($region->id, 'kubernetes', $cluster->organization_id),
                    'provider_project' => $cluster->project_id === null ? null : $this->connections->projectOf($region->id, 'kubernetes', $cluster->project_id)])->save();
                // Autoscaling is set once the cluster runs (CloudStack takes it on a scale).
                if ($autoscaling) {
                    $cluster->forceFill(['autoscaling' => true, 'min_workers' => $min, 'max_workers' => $max])->save();
                }
            } catch (Throwable $error) {
                if (! $error instanceof ProviderError) {
                    report($error);
                }
                $cluster->forceFill(['status' => ClusterStatus::Failed, 'pending_operation' => null, 'failure_message' => mb_substr($error->getMessage(), 0, 500)])->save();
                KubernetesClusterEvent::record($cluster, 'create', 'failed', $error->getMessage());
                event(new ClusterActionFinished($cluster, 'create', false, $error->getMessage()));
            }
        });

        return $cluster;
    }

    /** Start, stop or delete: refused while another action runs. */
    public function act(KubernetesCluster $cluster, string $action, User $user): KubernetesCluster
    {
        $cluster = $this->sync->refresh($cluster);
        [$from, $during] = match ($action) {
            'start' => [[ClusterStatus::Stopped], ClusterStatus::Starting],
            'stop' => [[ClusterStatus::Running], ClusterStatus::Stopping],
            'delete' => [[ClusterStatus::Running, ClusterStatus::Stopped, ClusterStatus::Alert, ClusterStatus::Failed], ClusterStatus::Deleting],
            default => throw new \InvalidArgumentException("Unknown action {$action}."),
        };
        if ($action === 'delete' && $cluster->provider_cluster_id === null) {
            // Never made in the cloud: gone at once.
            $cluster->forceFill(['status' => ClusterStatus::Deleted, 'deleted_at' => now(), 'pending_operation' => null])->save();
            KubernetesClusterEvent::record($cluster, 'delete', 'succeeded', null, $user->id);

            return $cluster;
        }
        if ($cluster->provider_job_id !== null || ! in_array($cluster->status, $from, true)) {
            throw new ConflictHttpException("The cluster is {$cluster->status->value}; it can't {$action} now.");
        }
        $cloud = $this->sync->cloud($cluster);
        $id = (string) $cluster->provider_cluster_id;
        try {
            $job = match ($action) {
                'start' => $cloud->startKubernetesCluster($id),
                'stop' => $cloud->stopKubernetesCluster($id),
                default => $cloud->deleteKubernetesCluster($id),
            };
        } catch (ProviderError $error) {
            throw new ConflictHttpException($error->getMessage());
        }
        $cluster->forceFill(['status' => $during, 'pending_operation' => $action, 'provider_job_id' => $job->id])->save();
        KubernetesClusterEvent::record($cluster, $action, 'requested', null, $user->id);

        return $cluster;
    }

    /** @return array{0: bool, 1: int|null, 2: int|null} autoscaling on, with its minimum and maximum workers */
    public function autoscaling(KubernetesVersion $version, bool $on, mixed $min, mixed $max, int $workers): array
    {
        if (! $on) {
            return [false, null, null];
        }
        if (! $version->supports_autoscaling) {
            throw ValidationException::withMessages(['autoscaling' => "Kubernetes {$version->name} doesn't support autoscaling in this cloud."]);
        }
        $min = (int) $min;
        $max = (int) $max;
        if ($min < 1 || $max < $min || $max > self::MAX_WORKERS || $workers < $min || $workers > $max) {
            throw ValidationException::withMessages(['max_workers' => 'Autoscaling: at least 1 worker, the maximum not below the minimum (at most '.self::MAX_WORKERS.'), and today\'s workers between them.']);
        }

        return [true, $min, $max];
    }
}
