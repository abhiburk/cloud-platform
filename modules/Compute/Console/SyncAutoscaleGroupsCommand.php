<?php

declare(strict_types=1);

namespace Modules\Compute\Console;

use Illuminate\Console\Command;
use Modules\Compute\Application\AutoscaleGroups;

/** Every minute: makes groups whose load balancer is ready, and keeps members in step with the cloud (docs/MACHINE_AUTOSCALING.md). */
final class SyncAutoscaleGroupsCommand extends Command
{
    protected $signature = 'platform:autoscale:sync';

    protected $description = 'Keep autoscale groups and their members in step with the cloud';

    public function handle(AutoscaleGroups $groups): int
    {
        $this->info($groups->syncAll().' autoscale group(s) looked at.');

        return self::SUCCESS;
    }
}
