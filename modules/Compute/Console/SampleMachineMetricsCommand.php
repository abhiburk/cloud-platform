<?php

declare(strict_types=1);

namespace Modules\Compute\Console;

use Illuminate\Console\Command;
use Modules\Compute\Application\MachineAlerts;
use Modules\Compute\Application\MachineMetrics;

/** Every five minutes: a reading of every running machine; readings past 30 days are dropped. */
final class SampleMachineMetricsCommand extends Command
{
    protected $signature = 'platform:machines:metrics';

    protected $description = 'Read every running machine\'s CPU, memory, disk and network figures';

    public function handle(MachineMetrics $metrics, MachineAlerts $alerts): int
    {
        $read = $metrics->sampleAll();
        $alerts->evaluateAll();   // alerts on the readings just taken (docs/MACHINE_ALERTS.md)
        $dropped = $metrics->prune();
        $this->info("Read {$read} machines; dropped {$dropped} old readings.");

        return self::SUCCESS;
    }
}
