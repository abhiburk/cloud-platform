<?php

declare(strict_types=1);

namespace Modules\Billing\Console;

use Illuminate\Console\Command;
use Modules\Billing\Application\Enforcement;

/** Every minute: CloudBill enforcement requests a webhook missed, and stops or starts still under way. */
final class SyncEnforcementCommand extends Command
{
    protected $signature = 'platform:billing:enforcement';

    protected $description = 'Carry out CloudBill enforcement requests and report them back';

    public function handle(Enforcement $enforcement): int
    {
        $enforcement->sync();

        return self::SUCCESS;
    }
}
