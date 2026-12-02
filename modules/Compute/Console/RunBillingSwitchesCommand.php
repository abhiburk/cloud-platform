<?php

declare(strict_types=1);

namespace Modules\Compute\Console;

use Illuminate\Console\Command;
use Modules\Compute\Application\Machines;

/** Every few minutes: makes the billing changes and resizes customers scheduled for the end of a machine's term or year. */
final class RunBillingSwitchesCommand extends Command
{
    protected $signature = 'platform:machines:billing-switches';

    protected $description = 'Make billing changes and resizes scheduled for the end of a machine\'s term or year';

    public function handle(Machines $machines): int
    {
        $this->info("Changed billing of {$machines->runBillingSwitches()} machines; {$machines->runScheduledResizes()} scheduled resize steps.");

        return self::SUCCESS;
    }
}
