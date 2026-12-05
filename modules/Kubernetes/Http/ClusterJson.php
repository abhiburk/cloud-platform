<?php

declare(strict_types=1);

namespace Modules\Kubernetes\Http;

use Modules\Kubernetes\Domain\KubernetesCluster;
use Modules\Kubernetes\Domain\KubernetesClusterEvent;
use Modules\Kubernetes\Domain\KubernetesNode;

/** A cluster as the API shows it (docs/KUBERNETES.md). */
final class ClusterJson
{
    /** @return array<string, mixed> */
    public static function of(KubernetesCluster $c, bool $detail = false): array
    {
        $json = [
            'object' => 'kubernetes_cluster',
            'id' => $c->id,
            'name' => $c->name,
            /** provisioning, running, stopping, stopped, starting, scaling, upgrading, deleting, deleted, failed, alert */
            'status' => $c->status->value,
            'pending_operation' => $c->pending_operation,
            'busy' => $c->status->busy() || $c->provider_job_id !== null,
            'region' => ['id' => $c->region_id, 'name' => $c->region->name ?? null, 'country_code' => $c->region->country_code ?? null],
            'version' => ['id' => $c->kubernetes_version_id, 'name' => $c->version->name ?? null, 'semantic_version' => $c->version->semantic_version ?? null],
            'plan' => ['id' => $c->size_id, 'name' => $c->size->name ?? null, 'cpu' => $c->size->cpu ?? null, 'memory_mb' => $c->size->memory_mb ?? null],
            'control_nodes' => $c->control_nodes,
            'ha' => $c->isHa(),
            'workers' => $c->workers,
            'autoscaling' => $c->autoscaling ? ['min' => $c->min_workers, 'max' => $c->max_workers] : null,
            'ssh_key' => $c->ssh_key_name,
            'public_ip' => $c->public_ip,
            'endpoint' => $c->endpoint,
            'failure_message' => $c->failure_message,
            'project_id' => $c->project_id,
            'created_at' => $c->created_at->toIso8601ZuluString(),
            'ready_at' => $c->ready_at?->toIso8601ZuluString(),
        ];
        if ($detail) {
            $diskGb = $c->node_disk_gb ?? (($c->size->disk_gb ?? 0) > 0 ? $c->size->disk_gb : null);
            $json['nodes'] = array_values($c->nodes()->orderBy('role')->orderBy('name')->get()->map(static fn (KubernetesNode $n): array => [
                'id' => $n->id, 'name' => $n->name, 'role' => $n->role, 'state' => $n->state, 'private_ip' => $n->private_ip, 'joined_at' => $n->joined_at->toIso8601ZuluString(),
                /** The node's root disk (GB), made and deleted with it. */
                'disk_gb' => $diskGb,
            ])->all());
            $json['events'] = array_values($c->events()->latest('created_at')->limit(50)->get()->map(static fn (KubernetesClusterEvent $e): array => [
                'action' => $e->action, 'outcome' => $e->outcome, 'message' => $e->message, 'at' => $e->created_at->toIso8601ZuluString(),
            ])->all());
            $json['node_disk_gb'] = $c->node_disk_gb;
        }

        return $json;
    }
}
