<?php

declare(strict_types=1);

namespace Modules\Compute\Application;

use Modules\Billing\Application\BillableResources;
use Modules\Billing\Application\PriceReference;
use Modules\Billing\Application\Prices;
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
    public function __construct(private BillableResources $billing, private Prices $prices) {}

    /**
     * What groups cost (CloudBill's quotes for the account, one call): a machine (with its disk) an hour, the group now,
     * at its minimum and maximum, an hour and about a month (730 h). Null when not billed or prices are unavailable.
     *
     * @param  list<AutoscaleGroup>  $groups
     * @return array<string, array{currency: string, per_machine_hour: string, per_hour: string, per_month: string, min_per_hour: string, max_per_hour: string, min_per_month: string, max_per_month: string}|null>
     */
    public function costs(BillingProfile $profile, array $groups): array
    {
        $refs = [];
        foreach ($groups as $g) {
            foreach (['member' => [$g->price_reference, 1], 'disk' => [$g->disk_price_reference, (int) $g->boot_disk_gb]] as $part => [$stored, $qty]) {
                $ref = PriceReference::fromArray($stored);
                if ($ref !== null && $qty > 0) {
                    $refs["{$g->id}:{$part}"] = $ref->times($qty);
                }
            }
        }
        try {
            $rates = $refs === [] ? [] : $this->prices->quote($profile, $refs);
        } catch (Throwable $e) {
            report($e);
            $rates = [];
        }
        $out = [];
        foreach ($groups as $g) {
            $member = $rates["{$g->id}:member"]['amount'] ?? null;
            if ($member === null || in_array($g->status, ['deleted', 'failed'], true)) {
                $out[$g->id] = null;

                continue;
            }
            $disk = $rates["{$g->id}:disk"]['amount']['amount'] ?? '0';
            $one = bcadd(is_numeric($member['amount']) ? (string) $member['amount'] : '0', is_numeric($disk) ? (string) $disk : '0', 6);   // a machine and its disk, an hour
            $hour = static fn (int $n): string => rtrim(rtrim(bcmul($one, (string) $n, 6), '0'), '.') ?: '0';
            $month = static fn (int $n): string => bcadd(bcmul(bcmul($one, (string) $n, 6), Prices::HOURS_PER_MONTH, 6), '0', 2);
            $now = $g->members_count ?? $g->members()->count();
            $out[$g->id] = ['currency' => (string) $member['currency'], 'per_machine_hour' => $hour(1), 'per_hour' => $hour($now), 'per_month' => $month($now),
                'min_per_hour' => $hour($g->min_members), 'max_per_hour' => $hour($g->max_members), 'min_per_month' => $month($g->min_members), 'max_per_month' => $month($g->max_members)];
        }

        return $out;
    }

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
