<?php

declare(strict_types=1);

namespace Modules\Compute\Application;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Modules\Billing\Application\BillableResources;
use Modules\Billing\Domain\BillingProfile;
use Modules\Catalog\Domain\CloudService;
use Modules\Catalog\Domain\CloudServiceCharge;
use Modules\Catalog\Domain\Extra;
use Modules\Compute\Domain\Machine;
use Modules\Compute\Domain\MachineStatus;
use Throwable;

/**
 * Bandwidth billing (docs/ADMIN_PLAN.md S4.5, Cloud services → Bandwidth). Each hour, a machine's traffic is the sum
 * of its network counters' increases (a counter that went down was reset: its new value is the increase). Outbound
 * beyond the plan's included GB for the calendar month (UTC), and inbound, are billed when the tenant charges them
 * (units gb_out, gb_in): as usage events of the meter of the unit's price on the machine's network.bandwidth
 * resource for that direction. Quantities are whole KB turned into GB as decimal strings: no floats.
 */
final class MachineBandwidth
{
    private const int KB_PER_GB = 1048576;

    public function __construct(private BillableResources $billing) {}

    /** Measures the hour starting at $hour for every machine with samples then, and reports what is billed. */
    public function run(CarbonImmutable $hour): int
    {
        $end = $hour->addHour();
        if ($end->isFuture()) {
            // A row is never measured twice: an hour measured before it ends would stay short.
            throw new InvalidArgumentException("The hour {$hour->toIso8601ZuluString()} hasn't ended yet.");
        }
        $ids = DB::table('machine_metrics')->where('sampled_at', '>=', $hour)->where('sampled_at', '<', $end)->distinct()->pluck('machine_id');
        foreach ($ids as $id) {
            try {
                $this->measure((string) $id, $hour);
            } catch (Throwable $exception) {
                report($exception);
            }
        }
        $this->report();
        $this->endBilling();

        return $ids->count();
    }

    /** @return array{0: int, 1: int} KB in and out during the hour */
    public static function traffic(string $machineId, CarbonImmutable $hour): array
    {
        $before = DB::table('machine_metrics')->where('machine_id', $machineId)->where('sampled_at', '<', $hour)->where('sampled_at', '>=', $hour->subHours(2))
            ->orderByDesc('sampled_at')->first(['net_in_kb', 'net_out_kb']);
        $samples = DB::table('machine_metrics')->where('machine_id', $machineId)->where('sampled_at', '>=', $hour)->where('sampled_at', '<', $hour->addHour())
            ->orderBy('sampled_at')->get(['net_in_kb', 'net_out_kb']);
        $in = $out = 0;
        $previous = $before;
        foreach ($samples as $s) {
            if ($previous !== null && $s->net_in_kb !== null && $previous->net_in_kb !== null) {
                $in += $s->net_in_kb >= $previous->net_in_kb ? $s->net_in_kb - $previous->net_in_kb : $s->net_in_kb;
            }
            if ($previous !== null && $s->net_out_kb !== null && $previous->net_out_kb !== null) {
                $out += $s->net_out_kb >= $previous->net_out_kb ? $s->net_out_kb - $previous->net_out_kb : $s->net_out_kb;
            }
            $previous = $s;
        }

        return [(int) $in, (int) $out];
    }

    /** KB as a GB decimal string (6 places, truncated). */
    public static function gb(int $kb): string
    {
        return intdiv($kb, self::KB_PER_GB).'.'.str_pad((string) intdiv(($kb % self::KB_PER_GB) * 1000000, self::KB_PER_GB), 6, '0', STR_PAD_LEFT);
    }

    private function measure(string $machineId, CarbonImmutable $hour): void
    {
        $machine = Machine::query()->with('size')->find($machineId);
        if ($machine === null || DB::table('machine_traffic')->where('machine_id', $machineId)->where('hour', $hour)->exists()) {
            return;
        }
        [$in, $out] = self::traffic($machineId, $hour);
        $monthStart = $hour->startOfMonth();
        $before = (int) DB::table('machine_traffic')->where('machine_id', $machineId)->where('hour', '>=', $monthStart)->where('hour', '<', $hour)->sum('out_kb');
        $included = (int) ($machine->size->included_traffic_gb ?? 0) * self::KB_PER_GB;
        $billableOut = max(0, $before + $out - $included) - max(0, $before - $included);
        DB::table('machine_traffic')->insertOrIgnore(['id' => (string) Str::uuid7(), 'machine_id' => $machineId, 'hour' => $hour, 'in_kb' => $in, 'out_kb' => $out,
            'billable_in_kb' => $in, 'billable_out_kb' => $billableOut, 'created_at' => now(), 'updated_at' => now()]);
    }

    /** Sends the billed hours not yet reported (a direction the tenant doesn't charge is skipped, and marked reported). */
    private function report(): void
    {
        $charges = $this->charges();
        foreach (DB::table('machine_traffic')->whereNull('reported_at')->orderBy('hour')->limit(2000)->get() as $row) {
            $machine = Machine::query()->whereKey((string) $row->machine_id)->first();
            if ($machine === null) {
                continue;
            }
            try {
                foreach (['out' => (int) $row->billable_out_kb, 'in' => (int) $row->billable_in_kb] as $direction => $kb) {
                    $charge = $charges[$direction] ?? null;
                    if ($charge === null || $kb === 0) {
                        continue;
                    }
                    $this->ensureResource($machine, $direction, $charge);
                    $hour = CarbonImmutable::parse($row->hour);
                    $this->billing->usage("bandwidth:{$machine->id}:{$direction}:{$hour->format('YmdH')}", $charge->cloudbill_meter ?? '', self::gb($kb),
                        $hour->addHour()->subSecond(), 'network.bandwidth', "{$machine->id}:{$direction}");
                }
                DB::table('machine_traffic')->where('id', $row->id)->update(['reported_at' => now()]);
            } catch (Throwable $exception) {
                report($exception);   // tried again next hour (event ids are deterministic)
            }
        }
    }

    /** @return array<'out'|'in', Extra> the priced directions (service on, unit with a price and a meter) */
    private function charges(): array
    {
        if (! CloudService::query()->where('key', 'outbound_traffic')->where('is_enabled', true)->exists()) {
            return [];
        }
        $out = [];
        foreach (CloudServiceCharge::query()->with('extra')->where('service_key', 'outbound_traffic')->whereIn('unit', ['gb_out', 'gb_in'])->get() as $c) {
            if ($c->extra?->cloudbill_offering !== null && $c->extra->cloudbill_meter !== null) {
                $out[$c->unit === 'gb_out' ? 'out' : 'in'] = $c->extra;
            }
        }

        return $out;
    }

    private function ensureResource(Machine $machine, string $direction, Extra $charge): void
    {
        $billing = $machine->bandwidth_billing ?? [];
        if (isset($billing[$direction])) {
            return;
        }
        $profile = BillingProfile::query()->where('organization_id', $machine->organization_id)->firstOrFail();
        $this->billing->register($profile, 'network.bandwidth', "{$machine->id}:{$direction}", (string) $charge->cloudbill_offering,
            "{$machine->name} ".($direction === 'out' ? 'outbound' : 'inbound').' traffic', $machine->running_since ?? $machine->created_at, ['machine_id' => $machine->id, 'machine' => $machine->name]);
        $billing[$direction] = ['offering' => (string) $charge->cloudbill_offering, 'meter' => (string) $charge->cloudbill_meter, 'billed_at' => now()->toIso8601ZuluString()];
        $machine->forceFill(['bandwidth_billing' => $billing])->save();
    }

    /** A destroyed machine's bandwidth resources end once its last hour is reported. */
    private function endBilling(): void
    {
        $done = Machine::query()->where('status', MachineStatus::Destroyed)->whereNotNull('bandwidth_billing')->whereNull('bandwidth_billing->ended_at')
            ->whereNotIn('id', DB::table('machine_traffic')->select('machine_id')->whereNull('reported_at'))->limit(500)->get();
        foreach ($done as $machine) {
            try {
                $billing = $machine->bandwidth_billing ?? [];
                foreach (['out', 'in'] as $direction) {
                    if (isset($billing[$direction])) {
                        $this->billing->terminate('network.bandwidth', "{$machine->id}:{$direction}", $machine->destroyed_at ?? now());
                    }
                }
                $machine->forceFill(['bandwidth_billing' => [...$billing, 'ended_at' => now()->toIso8601ZuluString()]])->save();
            } catch (Throwable $exception) {
                report($exception);
            }
        }
    }
}
