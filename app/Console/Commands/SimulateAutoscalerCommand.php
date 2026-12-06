<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Modules\Compute\Application\AutoscaleBilling;
use Modules\Compute\Application\AutoscaleGroups;
use Modules\Compute\Domain\AutoscaleGroup;
use Modules\Infrastructure\Simulated\SimulatedCloudStack;
use Modules\Kubernetes\Application\ClusterSync;
use Modules\Kubernetes\Domain\ClusterStatus;
use Modules\Kubernetes\Domain\KubernetesCluster;
use Modules\Kubernetes\Domain\KubernetesClusterEvent;

/**
 * Development: changing load on simulated Kubernetes clusters. Each run, every running simulated cluster with
 * autoscaling has `--chance` % odds that the autoscaler moves its workers to another number between its minimum and
 * maximum (nodes join or leave at once in the simulated cloud). The portal's sync then sees them and bills them as for
 * a real cluster. Each change is in the cluster's activity and in storage/logs/autoscale-simulation.log.
 * Active simulated autoscale groups (docs/MACHINE_AUTOSCALING.md) get the same odds to move their machines.
 */
final class SimulateAutoscalerCommand extends Command
{
    protected $signature = 'platform:simulator:autoscale {--chance=60 : odds (%) that a cluster scales this run} {--cluster= : only this cluster (portal id)}';

    protected $description = 'Development: the simulated cloud\'s autoscaler adds or removes workers of autoscaling clusters, as load would';

    public function handle(SimulatedCloudStack $cloud, ClusterSync $sync, AutoscaleGroups $groups, AutoscaleBilling $billing): int
    {
        if (app()->isProduction()) {
            $this->error('Not in production: the simulator is for development and tests.');

            return self::FAILURE;
        }
        $clusters = KubernetesCluster::query()->with('region.connection')->where('status', ClusterStatus::Running)->where('autoscaling', true)
            ->whereNull('provider_job_id')->whereNotNull('provider_cluster_id')->when($this->option('cluster'), fn ($q, $id) => $q->whereKey($id))->get()
            ->filter(fn (KubernetesCluster $c): bool => (bool) $c->region->connection?->simulated);
        foreach ($clusters as $cluster) {
            if (random_int(1, 100) > (int) $this->option('chance') || $cluster->min_workers === null || $cluster->max_workers === null || $cluster->min_workers === $cluster->max_workers) {
                continue;
            }
            $choices = array_values(array_diff(range($cluster->min_workers, $cluster->max_workers), [$cluster->workers]));
            $change = $cloud->simulateAutoscaler((string) $cluster->provider_cluster_id, $choices[array_rand($choices)]);
            $words = "Autoscaler (simulated load): {$change['from']} → {$change['to']} workers.";
            KubernetesClusterEvent::record($cluster, 'autoscale', 'succeeded', $words);
            $sync->refresh($cluster);   // nodes join or leave, and their billing starts or ends, now
            if (! app()->runningUnitTests()) {   // the log is for people watching a dev run
                Log::build(['driver' => 'single', 'path' => storage_path('logs/autoscale-simulation.log')])
                    ->info("{$cluster->name}: {$words}", ['cluster_id' => $cluster->id, 'nodes' => $cluster->control_nodes + $change['to']]);
            }
            $this->line("{$cluster->name}: {$words}");
        }
        $active = AutoscaleGroup::query()->with('region.connection')->where('status', 'active')->whereNotNull('provider_group_id')->get()
            ->filter(fn (AutoscaleGroup $g): bool => (bool) $g->region->connection?->simulated && $g->min_members < $g->max_members);
        foreach ($active as $group) {
            if (random_int(1, 100) > (int) $this->option('chance')) {
                continue;
            }
            $now = $group->members()->count();
            $choices = array_values(array_diff(range($group->min_members, $group->max_members), [$now]));
            $change = $cloud->simulateAutoscaleMembers((string) $group->provider_group_id, $choices[array_rand($choices)]);
            $groups->sync($group);   // members join or leave, and their billing starts or ends, now
            $billing->sync($group);
            $words = "Autoscale group (simulated load): {$change['from']} → {$change['to']} machines.";
            if (! app()->runningUnitTests()) {
                Log::build(['driver' => 'single', 'path' => storage_path('logs/autoscale-simulation.log')])->info("{$group->name}: {$words}", ['autoscale_group_id' => $group->id]);
            }
            $this->line("{$group->name}: {$words}");
        }

        return self::SUCCESS;
    }
}
