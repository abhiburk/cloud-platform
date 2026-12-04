<?php

declare(strict_types=1);

namespace Modules\Compute\Console;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Modules\Compute\Application\MachineSchedules;

#[Signature('platform:machines:schedules')]
#[Description('Run the machine schedules due now (start, stop, force stop, reboot)')]
final class RunMachineSchedulesCommand extends Command
{
    public function handle(MachineSchedules $schedules): int
    {
        $this->info($schedules->runDue().' schedule(s) ran.');

        return self::SUCCESS;
    }
}
