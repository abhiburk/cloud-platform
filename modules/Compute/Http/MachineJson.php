<?php

declare(strict_types=1);

namespace Modules\Compute\Http;

use App\Models\User;
use Modules\Compute\Domain\Machine;
use Modules\Compute\Domain\MachineEvent;
use Modules\Network\Domain\Network;

/** The machine as the API shows it. Prices are added by the caller from CloudBill quotes. */
final class MachineJson
{
    /**
     * @param  array<string, mixed>|null  $price
     * @return array<string, mixed>
     */
    public static function of(Machine $m, ?array $price = null, bool $events = false): array
    {
        return [
            'object' => 'machine', 'id' => $m->id, 'name' => $m->name, 'status' => $m->status->value, 'busy' => $m->status->isBusy(),
            'pending_operation' => $m->pending_operation, 'failure_message' => $m->failure_message,
            'region' => ['id' => $m->region->id, 'code' => $m->region->code, 'name' => $m->region->name, 'location' => $m->region->location, 'country_code' => $m->region->country_code],
            'image' => ['id' => $m->image->id, 'name' => $m->image->name, 'os_family' => $m->image->os_family, 'icon_url' => $m->image->iconUrl(), 'access' => $m->image->access()],
            'size' => ['id' => $m->size->id, 'code' => $m->size->code, 'name' => $m->size->name, 'cpu' => $m->size->cpu, 'memory_mb' => $m->size->memory_mb, 'disk_gb' => $m->size->disk_gb],
            // The boot disk: chosen with the machine (billed as a volume), or included in an older size.
            'boot_disk_gb' => $m->boot_disk_gb ?? $m->size->disk_gb, 'boot_disk_separate' => $m->boot_disk_gb !== null,
            'project' => ['id' => $m->project_id, 'name' => $m->project->name],
            'network' => ($n = $m->network_id === null ? null : Network::query()->whereKey($m->network_id)->first()) === null ? null : ['id' => $n->id, 'name' => $n->name, 'cidr' => $n->cidr],
            'billing_cycle' => $m->billing_cycle, 'paid_monthly' => $m->paid_monthly, 'billing_change_pending' => $m->pending_billing_change !== null, 'licence_name' => $m->licence_name,
            'billing_switch' => $m->billing_switch_to === null ? null : ['to' => $m->billing_switch_to, 'at' => $m->billing_switch_at?->toIso8601ZuluString()],
            'scheduled_resize' => $m->scheduled_size_id === null ? null : ['size' => ['id' => $m->scheduled_size_id, 'name' => $m->scheduledSize?->name], 'at' => $m->scheduled_resize_at?->toIso8601ZuluString()],
            'public_ipv4' => $m->public_ipv4, 'public_ip' => $m->public_ip, 'private_ip' => $m->private_ip, 'ssh_key_name' => $m->ssh_key_name,
            'price' => $price,
            'created_at' => $m->created_at->toIso8601ZuluString(), 'running_since' => $m->running_since?->toIso8601ZuluString(),
            'destroyed_at' => $m->destroyed_at?->toIso8601ZuluString(),
            'events' => $events ? array_values($m->events()->latest()->limit(30)->get()->map(static fn (MachineEvent $e): array => [
                'action' => $e->action, 'outcome' => $e->outcome, 'message' => $e->message, 'user' => $e->user_id === null ? null : User::query()->whereKey($e->user_id)->value('name'),
                'at' => $e->created_at->toIso8601ZuluString(),
            ])->all()) : null,
        ];
    }
}
