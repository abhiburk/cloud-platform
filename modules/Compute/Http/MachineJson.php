<?php

declare(strict_types=1);

namespace Modules\Compute\Http;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Modules\Compute\Application\MachineAddons;
use Modules\Compute\Application\MachineBandwidth;
use Modules\Compute\Domain\AffinityGroup;
use Modules\Compute\Domain\Machine;
use Modules\Compute\Domain\MachineAddon;
use Modules\Compute\Domain\MachineEvent;
use Modules\Marketplace\Application\Apps;
use Modules\Marketplace\Domain\App;
use Modules\Network\Application\SecurityGroups;
use Modules\Network\Domain\Network;
use Modules\Network\Domain\PublicIp;
use Modules\Network\Domain\SecurityGroup;

/** The machine as the API shows it. Prices are added by the caller from CloudBill quotes. */
final class MachineJson
{
    /** @return array<string, mixed>|null */
    private static function app(Machine $m): ?array
    {
        $app = App::query()->find($m->marketplace_app_id);
        if ($app === null) {
            return null;
        }
        $values = ['public_ip' => $m->public_ip ?? 'its public IP', 'username' => $m->image->defaultUsername(), 'machine_name' => $m->name, 'hostname' => $m->name];
        $ready = $m->running_since?->addMinutes($app->install_minutes ?? 0);

        return ['id' => $app->id, 'slug' => $app->slug, 'name' => $app->name, 'logo_url' => $app->logoUrl(), 'version' => $m->marketplace_app_version,
            'ports' => $app->ports, 'install_minutes' => $app->install_minutes,
            'after_install' => $app->after_install === null ? null : Apps::fill($app->after_install, $values),
            // An estimate from the app's stated install time: we never read the machine's own state.
            'installing' => $ready === null || $ready->isFuture(), 'ready_at' => $ready?->toIso8601ZuluString()];
    }

    /**
     * @param  array<string, mixed>|null  $price
     * @return array<string, mixed>
     */
    public static function of(Machine $m, ?array $price = null, bool $events = false): array
    {
        return [
            'object' => 'machine', 'id' => $m->id, 'name' => $m->name, 'display_name' => $m->display_name,
            /** Its security groups, and whether its network takes them (none: the cloud's default group). */
            'security_groups' => ($m->relationLoaded('securityGroups') ? $m->securityGroups : $m->securityGroups()->get())->map(static fn (SecurityGroup $g): array => ['id' => $g->id, 'name' => $g->name])->values()->all(),
            'security_groups_enabled' => $m->network_id !== null && ($network = Network::query()->find($m->network_id)) !== null && SecurityGroups::on($network),
            'affinity_groups' => ($m->relationLoaded('affinityGroups') ? $m->affinityGroups : $m->affinityGroups()->get())->map(static fn (AffinityGroup $g): array => ['id' => $g->id, 'name' => $g->name, 'type_label' => AffinityGroup::TYPES[$g->type] ?? $g->type])->values()->all(), 'status' => $m->status->value, 'busy' => $m->status->isBusy() || $m->pending_operation !== null,
            'pending_operation' => $m->pending_operation, 'failure_message' => $m->failure_message,
            'region' => ['id' => $m->region->id, 'code' => $m->region->code, 'name' => $m->region->name, 'location' => $m->region->location, 'country_code' => $m->region->country_code],
            'image' => ['id' => $m->image->id, 'name' => $m->image->name, 'os_family' => $m->image->os_family, 'icon_url' => $m->image->iconUrl(), 'access' => $m->image->access()],
            'size' => ['id' => $m->size->id, 'code' => $m->size->code, 'name' => $m->size->name, 'cpu' => $m->cpu, 'memory_mb' => $m->memory_mb, 'custom' => $m->size->is_custom, 'disk_gb' => $m->size->disk_gb],
            // The boot disk: chosen with the machine (billed as a volume), or included in an older size.
            'boot_disk_gb' => $m->boot_disk_gb ?? $m->size->disk_gb, 'boot_disk_separate' => $m->boot_disk_gb !== null,
            'project' => ['id' => $m->project_id, 'name' => $m->project->name],
            'network' => ($n = $m->network_id === null ? null : Network::query()->whereKey($m->network_id)->first()) === null ? null : ['id' => $n->id, 'name' => $n->name, 'cidr' => $n->cidr],
            'billing_cycle' => $m->billing_cycle, 'paid_monthly' => $m->paid_monthly, 'billing_change_pending' => $m->pending_billing_change !== null, 'licence_name' => $m->licence_name,
            'billing_switch' => $m->billing_switch_to === null ? null : ['to' => $m->billing_switch_to, 'at' => $m->billing_switch_at?->toIso8601ZuluString()],
            'scheduled_resize' => $m->scheduled_size_id === null ? null : ['size' => ['id' => $m->scheduled_size_id, 'name' => $m->scheduledSize?->name], 'at' => $m->scheduled_resize_at?->toIso8601ZuluString()],
            'public_ipv4' => $m->public_ipv4, 'public_ip' => $m->public_ip,
            // This month's traffic (UTC), from the hourly bandwidth metering; the plan's included outbound GB.
            'traffic' => ($t = DB::table('machine_traffic')->where('machine_id', $m->id)->where('hour', '>=', now()->utc()->startOfMonth())->selectRaw('coalesce(sum(in_kb), 0) as i, coalesce(sum(out_kb), 0) as o, coalesce(sum(billable_out_kb), 0) as b')->first()) === null ? null
                : ['in_gb' => MachineBandwidth::gb((int) $t->i), 'out_gb' => MachineBandwidth::gb((int) $t->o), 'billed_out_gb' => MachineBandwidth::gb((int) $t->b), 'included_out_gb' => $m->size->included_traffic_gb],
            'iso' => $m->iso_status === null ? null : ['id' => (string) $m->iso_id, 'name' => $m->iso_name, 'status' => $m->iso_status],
            'public_ip_id' => $m->public_ipv4 ? PublicIp::query()->where('machine_id', $m->id)->whereIn('status', ['acquiring', 'ready', 'failed'])->latest()->value('id') : null, 'private_ip' => $m->private_ip, 'ssh_key_name' => $m->ssh_key_name,
            'price' => $price,
            // The marketplace app it was made from: in full on its own page (notes filled in), just the id in lists.
            'app' => $m->marketplace_app_id === null ? null : ($events ? self::app($m) : ['id' => $m->marketplace_app_id]),
            // Its add-ons (docs/ADDONS.md), on its own page only; removed ones drop off.
            'addons' => $events ? array_values($m->addons()->with('extra')->whereIn('status', ['pending', 'active'])->oldest()->get()->map(static fn (MachineAddon $a): array => MachineAddons::json($a))->all()) : null,
            'created_at' => $m->created_at->toIso8601ZuluString(), 'running_since' => $m->running_since?->toIso8601ZuluString(),
            'destroyed_at' => $m->destroyed_at?->toIso8601ZuluString(),
            'events' => $events ? array_values($m->events()->latest()->limit(30)->get()->map(static fn (MachineEvent $e): array => [
                'action' => $e->action, 'outcome' => $e->outcome, 'message' => $e->message, 'user' => $e->user_id === null ? null : User::query()->whereKey($e->user_id)->value('name'),
                'at' => $e->created_at->toIso8601ZuluString(),
            ])->all()) : null,
        ];
    }
}
