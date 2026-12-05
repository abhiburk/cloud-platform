<?php

declare(strict_types=1);

namespace Modules\Kubernetes\Application;

use Modules\Infrastructure\Application\Connections;
use Modules\Infrastructure\Contracts\ProviderError;
use Modules\Infrastructure\Domain\Connection;
use Modules\Kubernetes\Domain\KubernetesVersion;

/**
 * The Kubernetes versions each connection's cloud runs (docs/KUBERNETES.md): synced from it (new ones arrive not
 * offered; staff choose), ones it dropped marked missing. Adding a version is done in CloudStack itself (root admin).
 */
final readonly class KubernetesVersions
{
    public function __construct(private Connections $connections) {}

    /** @return int versions now known for the connection */
    public function sync(Connection $connection): int
    {
        try {
            $remote = $this->connections->for($connection)->kubernetesVersions();
        } catch (ProviderError) {
            return 0;   // the cloud has no Kubernetes Service, or isn't reachable: nothing changes
        }
        $seen = [];
        foreach ($remote as $v) {
            KubernetesVersion::query()->updateOrCreate(['connection_id' => $connection->id, 'provider_version_id' => $v->id], [
                'name' => $v->name, 'semantic_version' => $v->semanticVersion, 'min_cpu' => $v->minCpu, 'min_memory_mb' => $v->minMemoryMb, 'supports_ha' => $v->supportsHa,
                'supports_autoscaling' => $v->supportsAutoscaling, 'provider_zone_id' => $v->zoneId, 'missing_at' => $v->enabled && $v->ready ? null : now(),
            ]);
            $seen[] = $v->id;
        }
        KubernetesVersion::query()->where('connection_id', $connection->id)->whereNotIn('provider_version_id', $seen)->whereNull('missing_at')->update(['missing_at' => now()]);

        return count($seen);
    }

    public function syncAll(): int
    {
        $count = 0;
        foreach (Connection::query()->with('provider')->where('is_active', true)->get() as $connection) {
            if ($connection->provider->code === 'cloudstack') {
                $count += $this->sync($connection);
            }
        }

        return $count;
    }
}
