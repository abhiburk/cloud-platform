<?php

declare(strict_types=1);

namespace Modules\Kubernetes\Application;

use Illuminate\Support\Facades\DB;
use Modules\Infrastructure\Application\Connections;
use Modules\Infrastructure\Contracts\CloudProvider;
use Modules\Infrastructure\Contracts\KubernetesCluster as CloudCluster;
use Modules\Infrastructure\Contracts\ProviderError;
use Modules\Kubernetes\Domain\ClusterStatus;
use Modules\Kubernetes\Domain\KubernetesCluster;
use Modules\Kubernetes\Domain\KubernetesClusterEvent;
use Modules\Kubernetes\Domain\KubernetesNode;
use Throwable;

/**
 * Keeps a cluster in step with the cloud (docs/KUBERNETES.md): finishes its pending job (with the outcome in its
 * activity), then copies what the cloud reports — state, workers, autoscaling, network, IP, endpoint — and its nodes
 * (new VMs joining, removed ones ending, as manual scaling or the autoscaler changes them).
 */
final readonly class ClusterSync
{
    public function __construct(private Connections $connections, private KubernetesBilling $billing) {}

    public function cloud(KubernetesCluster $cluster): CloudProvider
    {
        return $this->connections->forOwner($cluster->region_id, 'kubernetes', $cluster->organization_id, $cluster->provider_account, $cluster->provider_project);
    }

    public function refresh(KubernetesCluster $cluster): KubernetesCluster
    {
        $providerId = $cluster->provider_cluster_id;
        if ($cluster->status === ClusterStatus::Deleted || $providerId === null) {
            return $cluster;
        }
        $cloud = $this->cloud($cluster);
        if ($cluster->provider_job_id !== null) {
            $job = $cloud->job($cluster->provider_job_id);
            if ($job->isFinished()) {
                $action = $cluster->pending_operation ?? 'update';
                $ok = $job->status === 'succeeded';
                $cluster->forceFill(['provider_job_id' => null, 'pending_operation' => null, 'failure_message' => $ok ? null : mb_substr((string) $job->error, 0, 500)])->save();
                KubernetesClusterEvent::record($cluster, $action, $ok ? 'succeeded' : 'failed', $ok ? null : $job->error);
                if (! $ok && $action === 'create') {
                    $cluster->forceFill(['status' => ClusterStatus::Failed])->save();
                }
                event(new ClusterActionFinished($cluster, $action, $ok, $ok ? null : $job->error));
                // Autoscaling chosen at create: CloudStack's create takes no autoscaling, so it is turned on now (a scale).
                if ($ok && $action === 'create' && $cluster->autoscaling && $cluster->min_workers !== null && $cluster->max_workers !== null) {
                    try {
                        $scale = $cloud->scaleKubernetesCluster($providerId, null, null, [], true, $cluster->min_workers, $cluster->max_workers);
                        $cluster->forceFill(['status' => ClusterStatus::Scaling, 'pending_operation' => 'autoscale', 'provider_job_id' => $scale->id, 'ready_at' => $cluster->ready_at ?? now()])->save();
                        KubernetesClusterEvent::record($cluster, 'autoscale', 'requested', "Autoscaling on: {$cluster->min_workers} to {$cluster->max_workers} workers.");

                        return $cluster;
                    } catch (ProviderError $error) {
                        KubernetesClusterEvent::record($cluster, 'autoscale', 'failed', $error->getMessage());
                    }
                }
            }
        }
        $remote = $cloud->kubernetesCluster($providerId);
        if ($remote === null) {
            if ($cluster->status === ClusterStatus::Deleting || $cluster->provider_job_id === null) {
                $this->gone($cluster);
                $this->billing->sync($cluster);
            }

            return $cluster;
        }
        $this->copy($cluster, $remote);
        $this->billing->sync($cluster);

        return $cluster;
    }

    /** @return int clusters looked at */
    public function refreshAll(): int
    {
        $clusters = KubernetesCluster::query()->whereNotIn('status', [ClusterStatus::Deleted, ClusterStatus::Failed])->whereNotNull('provider_cluster_id')->limit(500)->get();
        foreach ($clusters as $cluster) {
            try {
                $this->refresh($cluster);
            } catch (Throwable $e) {
                if (! $e instanceof ProviderError) {
                    report($e);
                }
            }
        }

        return $clusters->count();
    }

    private function copy(KubernetesCluster $cluster, CloudCluster $remote): void
    {
        DB::transaction(function () use ($cluster, $remote): void {
            $status = $cluster->provider_job_id !== null && $cluster->status->busy() ? $cluster->status : ClusterStatus::fromCloud($remote->state);
            $cluster->forceFill([
                'status' => $status, 'workers' => $remote->workers, 'control_nodes' => max(1, $remote->controlNodes), 'autoscaling' => $remote->autoscaling,
                'min_workers' => $remote->minSize, 'max_workers' => $remote->maxSize, 'provider_network_id' => $remote->networkId, 'provider_public_ip_id' => $remote->publicIpId,
                'public_ip' => $remote->publicIp, 'endpoint' => $remote->endpoint,
                'ready_at' => $cluster->ready_at ?? ($status === ClusterStatus::Running ? now() : null),
            ])->save();
            $now = now();
            $known = KubernetesNode::query()->where('kubernetes_cluster_id', $cluster->id)->whereNull('removed_at')->get()->keyBy('provider_vm_id');
            $present = [];
            foreach ($remote->nodes as $node) {
                $present[] = $node->id;
                $row = $known->get($node->id);
                if ($row === null) {
                    KubernetesNode::query()->create(['kubernetes_cluster_id' => $cluster->id, 'provider_vm_id' => $node->id, 'name' => $node->name, 'role' => $node->role,
                        'state' => $node->state, 'private_ip' => $node->privateIp, 'joined_at' => $now]);

                    continue;
                }
                $row->forceFill(['name' => $node->name, 'state' => $node->state, 'private_ip' => $node->privateIp])->save();
            }
            KubernetesNode::query()->where('kubernetes_cluster_id', $cluster->id)->whereNull('removed_at')->whereNotIn('provider_vm_id', $present)
                ->update(['removed_at' => $now, 'state' => 'Destroyed', 'updated_at' => $now]);
        });
    }

    private function gone(KubernetesCluster $cluster): void
    {
        $now = now();
        $cluster->forceFill(['status' => ClusterStatus::Deleted, 'deleted_at' => $cluster->deleted_at ?? $now, 'provider_job_id' => null, 'pending_operation' => null])->save();
        KubernetesNode::query()->where('kubernetes_cluster_id', $cluster->id)->whereNull('removed_at')->update(['removed_at' => $now, 'state' => 'Destroyed', 'updated_at' => $now]);
        event(new ClusterActionFinished($cluster, 'delete', true, null));
    }
}
