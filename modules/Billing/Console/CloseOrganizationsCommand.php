<?php

declare(strict_types=1);

namespace Modules\Billing\Console;

use Illuminate\Console\Command;
use Modules\Billing\Application\OrganizationClosure;

/** Hourly: closes organizations whose grace period is over, and their billing accounts once the wallet is empty. */
final class CloseOrganizationsCommand extends Command
{
    protected $signature = 'platform:organizations:close';

    protected $description = 'Close organizations whose closing date has come, and their CloudBill billing accounts';

    public function handle(OrganizationClosure $closure): int
    {
        $this->info("Changed {$closure->run()} organizations.");

        return self::SUCCESS;
    }
}
