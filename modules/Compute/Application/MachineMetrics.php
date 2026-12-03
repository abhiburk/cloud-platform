<?php

declare(strict_types=1);

namespace Modules\Compute\Application;

use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\Date;
use Modules\Compute\Domain\Machine;
use Modules\Compute\Domain\MachineStatus;
use Modules\Infrastructure\Application\Connections;
use stdClass;

/**
 * Machine metrics: a reading of every running machine every few minutes (CloudStack's listVirtualMachinesMetrics), kept
 * 30 days, and the series a chart shows for a time range.
 */
final readonly class MachineMetrics
{
    public const int KEEP_DAYS = 30;

    /** Range → [bucket, minutes]: 12 to 120 points a chart. */
    public const array RANGES = ['1h' => ['5 minutes', 60], '24h' => ['15 minutes', 1440], '7d' => ['2 hours', 10080], '30d' => ['6 hours', 43200]];

    /** A reading older than this is not "now" (sampling stopped, or the machine did). */
    private const int FRESH_MINUTES = 15;

    public function __construct(private Connections $connections, private ConnectionInterface $db) {}

    /** Reads every running machine once; returns how many were read. One machine's failure never stops the rest. */
    public function sampleAll(): int
    {
        $count = 0;
        Machine::query()->where('status', MachineStatus::Running)->whereNotNull('provider_vm_id')->with('size')
            ->each(function (Machine $machine) use (&$count): void {
                try {
                    $count += $this->sample($machine) ? 1 : 0;
                } catch (\Throwable $exception) {
                    report($exception);
                }
            });

        return $count;
    }

    /**
     * One reading, at the current minute (a second run in the same minute changes nothing). Rates come from the
     * previous reading's counters; after a reboot the counters start again, so that reading has no rates.
     */
    public function sample(Machine $machine): bool
    {
        $m = $machine->provider_vm_id === null ? null : $this->connections->forRegion($machine->region_id)->virtualMachineMetrics($machine->provider_vm_id);
        if ($m === null) {
            return false;
        }
        $now = Date::now()->toImmutable()->startOfMinute();
        $previous = $this->db->table('machine_metrics')->where('machine_id', $machine->id)->where('sampled_at', '<', $now)
            ->where('sampled_at', '>=', $now->subHour())->orderByDesc('sampled_at')->first();
        $seconds = $previous === null ? 0 : $now->getTimestamp() - CarbonImmutable::parse($previous->sampled_at)->getTimestamp();
        $rate = static fn (int $kb, string $column): ?string => $previous === null || $seconds <= 0 || $kb < (int) $previous->{$column}
            ? null : number_format(($kb - (int) $previous->{$column}) / $seconds, 2, '.', '');

        $this->db->table('machine_metrics')->insertOrIgnore([
            'machine_id' => $machine->id, 'sampled_at' => $now,
            'cpu_percent' => number_format($m->cpuUsedPercent, 2, '.', ''),
            'memory_used_mb' => intdiv(max(0, $m->memoryKbs - $m->memoryFreeKbs), 1024), 'memory_total_mb' => intdiv($m->memoryKbs, 1024),
            'disk_read_kbps' => $rate($m->diskKbsRead, 'disk_read_kb'), 'disk_write_kbps' => $rate($m->diskKbsWrite, 'disk_write_kb'),
            'net_in_kbps' => $rate($m->networkKbsRead, 'net_in_kb'), 'net_out_kbps' => $rate($m->networkKbsWrite, 'net_out_kb'),
            'boot_disk_used_gb' => $m->rootDiskUsedBytes === null ? null : number_format($m->rootDiskUsedBytes / 1024 ** 3, 2, '.', ''),
            'disk_read_kb' => $m->diskKbsRead, 'disk_write_kb' => $m->diskKbsWrite, 'net_in_kb' => $m->networkKbsRead, 'net_out_kb' => $m->networkKbsWrite,
        ]);

        return true;
    }

    /** Drops readings past the keeping period; returns how many. */
    public function prune(): int
    {
        return $this->db->table('machine_metrics')->where('sampled_at', '<', Date::now()->subDays(self::KEEP_DAYS))->delete();
    }

    /**
     * The latest reading (only while it is recent) and the range's series: averages per bucket, plus the busiest
     * moment's CPU. Empty buckets (machine stopped) are simply missing.
     *
     * @return array<string, mixed>
     */
    public function series(Machine $machine, string $range): array
    {
        [$bucket, $minutes] = self::RANGES[$range];
        $now = Date::now()->toImmutable();
        $latest = $this->db->table('machine_metrics')->where('machine_id', $machine->id)->orderByDesc('sampled_at')->first();
        $fresh = $latest !== null && $machine->status === MachineStatus::Running
            && CarbonImmutable::parse($latest->sampled_at)->greaterThanOrEqualTo($now->subMinutes(self::FRESH_MINUTES));

        $points = $this->db->table('machine_metrics')->where('machine_id', $machine->id)
            ->where('sampled_at', '>=', $now->subMinutes($minutes))
            ->selectRaw("date_bin(?::interval, sampled_at, timestamptz '2000-01-01') as t", [$bucket])
            ->selectRaw('round(avg(cpu_percent), 2) as cpu, max(cpu_percent) as cpu_max, round(avg(memory_used_mb)) as memory_mb')
            ->selectRaw('round(avg(disk_read_kbps), 2) as disk_read_kbps, round(avg(disk_write_kbps), 2) as disk_write_kbps')
            ->selectRaw('round(avg(net_in_kbps), 2) as net_in_kbps, round(avg(net_out_kbps), 2) as net_out_kbps')
            ->groupBy('t')->orderBy('t')->get();
        $number = static fn (mixed $v): ?float => $v === null ? null : (float) $v;

        return [
            'range' => $range, 'bucket' => $bucket,
            'latest' => ! $fresh ? null : [
                'sampled_at' => CarbonImmutable::parse($latest->sampled_at)->toIso8601ZuluString(),
                'cpu_percent' => (float) $latest->cpu_percent, 'cpu_count' => $machine->size->cpu,
                'memory_used_mb' => (int) $latest->memory_used_mb, 'memory_total_mb' => (int) $latest->memory_total_mb,
                'boot_disk_used_gb' => $number($latest->boot_disk_used_gb), 'boot_disk_gb' => $machine->boot_disk_gb ?? $machine->size->disk_gb,
                'disk_read_kbps' => $number($latest->disk_read_kbps), 'disk_write_kbps' => $number($latest->disk_write_kbps),
                'net_in_kbps' => $number($latest->net_in_kbps), 'net_out_kbps' => $number($latest->net_out_kbps),
            ],
            'points' => array_values($points->map(static fn (stdClass $p): array => [
                't' => CarbonImmutable::parse($p->t)->toIso8601ZuluString(), 'cpu_percent' => (float) $p->cpu, 'cpu_max_percent' => (float) $p->cpu_max,
                'memory_used_mb' => (int) $p->memory_mb, 'disk_read_kbps' => $number($p->disk_read_kbps), 'disk_write_kbps' => $number($p->disk_write_kbps),
                'net_in_kbps' => $number($p->net_in_kbps), 'net_out_kbps' => $number($p->net_out_kbps),
            ])->all()),
        ];
    }
}
