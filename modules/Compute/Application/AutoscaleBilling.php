<?php

declare(strict_types=1);

namespace Modules\Compute\Application;

use Modules\Billing\Application\BillableResources;
use Modules\Billing\Domain\BillingProfile;
use Modules\Compute\Domain\AutoscaleGroup;
use Modules\Compute\Domain\AutoscaleMember;
use Throwable;

/**
 * Autoscale groups in CloudBill (docs/MACHINE_AUTOSCALING.md), hourly: each member as a machine on the group's plan
 * (`compute.instance`) and, for plans without a disk, its boot disk (`storage.volume`, GB), both under the member's
 * id, from when it joined until it was removed. So the bill is exactly the machines the group ran. Its load balancer
 * is billed as any load balancer. Retried by platform:autoscale:sync until CloudBill has it.
 */
final readonly class AutoscaleBilling
{
    public function __construct(private BillableResources $billing) {}

    /** @return int groups with billing work done */
    public function syncAll(): int
    {
        $open = AutoscaleGroup::query()->whereNotNull('price_reference')->whereNull('billing_ended_at')->where(fn ($g) => $g
            ->whereHas('allMembers', fn ($m) => $m->where(fn ($q) => $q->whereNull('billed_at')->whereNull('removed_at'))
                ->orWhere(fn ($q) => $q->whereNull('billing_ended_at')->whereNotNull('removed_at')))
            ->orWhere(fn ($q) => $q->where('status', 'deleted')->whereNotNull('billed_at')))
            ->limit(500)->get();
        foreach ($open as $group) {
            try {
                $this->sync($group);
            } catch (Throwable $e) {
                report($e);
            }
        }

        return $open->count();
    }

    public function sync(AutoscaleGroup $group): void
    {
        $member = $group->price_reference;
        if ($member === null) {
            return;
        }
        $disk = $group->disk_price_reference;
        $diskGb = (int) $group->boot_disk_gb;
        $meta = ['autoscale_group' => $group->name, 'project_id' => (string) $group->project_id, 'size' => (string) $group->size->code];
        $profile = null;
        foreach (AutoscaleMember::query()->where('autoscale_group_id', $group->id)->whereNull('billing_ended_at')->get() as $m) {
            if ($m->billed_at === null && $m->removed_at === null) {
                $profile ??= BillingProfile::query()->where('organization_id', $group->organization_id)->firstOrFail();
                $this->billing->register($profile, 'compute.instance', $m->id, $member['offering'], "{$group->name} machine {$m->name}", $m->joined_at, $meta, 'hourly');
                if ($disk !== null) {
                    $this->billing->register($profile, 'storage.volume', $m->id, $disk['offering'], "{$group->name} machine {$m->name} disk ({$diskGb} GB)", $m->joined_at, $meta, 'hourly', (string) $diskGb);
                }
                $m->forceFill(['billed_at' => now()])->save();
                if ($group->billed_at === null) {
                    $group->forceFill(['billed_at' => now()])->save();
                }

                continue;
            }
            if ($m->removed_at !== null) {
                if ($m->billed_at !== null) {
                    $this->billing->terminate('compute.instance', $m->id, $m->removed_at);
                    if ($disk !== null) {
                        $this->billing->terminate('storage.volume', $m->id, $m->removed_at);
                    }
                }
                $m->forceFill(['billing_ended_at' => now()])->save();
            }
        }
        $open = AutoscaleMember::query()->where('autoscale_group_id', $group->id)->whereNotNull('billed_at')->whereNull('billing_ended_at')->exists();
        if ($group->status === 'deleted' && $group->billed_at !== null && ! $open) {
            $group->forceFill(['billing_ended_at' => now()])->save();
        }
    }
}
