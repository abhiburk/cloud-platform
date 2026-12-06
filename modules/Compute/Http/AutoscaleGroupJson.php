<?php

declare(strict_types=1);

namespace Modules\Compute\Http;

use Modules\Compute\Domain\AutoscaleGroup;
use Modules\Compute\Domain\AutoscaleMember;

/** An autoscale group as the API returns it. */
final class AutoscaleGroupJson
{
    /**
     * @param  array<string, mixed>|null  $cost  from AutoscaleBilling::costs
     * @return array<string, mixed>
     */
    public static function of(AutoscaleGroup $g, bool $members = false, ?array $cost = null): array
    {
        $lb = $g->loadBalancer;

        return ['object' => 'autoscale_group', 'id' => $g->id, 'name' => $g->name, 'status' => $g->status, 'pending_operation' => $g->pending_operation,
            'busy' => in_array($g->status, ['creating', 'updating', 'deleting'], true), 'cost' => $cost,
            'failure_message' => $g->failure_message, 'project_id' => $g->project_id,
            'region' => ['id' => $g->region_id, 'name' => $g->region->name],
            'network' => ['id' => $g->network_id, 'name' => $g->network->name],
            'address' => $g->publicIp->address, 'public_ip_id' => $g->public_ip_id,
            'load_balancer' => $lb === null ? null : ['id' => $lb->id, 'public_port' => $lb->public_port, 'private_port' => $lb->private_port, 'algorithm' => $lb->algorithm, 'status' => $lb->status],
            'plan' => ['id' => $g->size_id, 'name' => $g->size->name, 'cpu' => $g->size->cpu, 'memory_mb' => $g->size->memory_mb, 'disk_gb' => $g->size->disk_gb],
            'image' => ['id' => $g->image_id, 'name' => $g->image->name], 'ssh_key_name' => $g->ssh_key_name, 'boot_disk_gb' => $g->boot_disk_gb,
            'min_members' => $g->min_members, 'max_members' => $g->max_members,
            'member_count' => $g->members_count ?? $g->members()->count(),
            'scale_up' => ['metric' => $g->scale_up_metric, 'threshold' => $g->scale_up_threshold, 'minutes' => $g->scale_up_minutes, 'text' => $g->ruleText(true)],
            'scale_down' => ['metric' => $g->scale_down_metric, 'threshold' => $g->scale_down_threshold, 'minutes' => $g->scale_down_minutes, 'text' => $g->ruleText(false)],
            'members' => $members ? array_values($g->allMembers()->where(fn ($q) => $q->whereNull('removed_at')->orWhere('removed_at', '>', now()->subDays(7)))
                ->orderByDesc('joined_at')->limit(100)->get()->map(static fn (AutoscaleMember $m): array => ['id' => $m->id, 'name' => $m->name, 'state' => $m->removed_at === null ? $m->state : 'Removed',
                    'private_ip' => $m->private_ip, 'joined_at' => $m->joined_at->toIso8601String(), 'removed_at' => $m->removed_at?->toIso8601String()])->all()) : null,
            'ready_at' => $g->ready_at?->toIso8601String(), 'created_at' => $g->created_at->toIso8601String()];
    }
}
