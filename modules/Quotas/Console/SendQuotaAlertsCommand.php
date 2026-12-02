<?php

declare(strict_types=1);

namespace Modules\Quotas\Console;

use Illuminate\Console\Command;
use Modules\Quotas\Application\QuotaAlerts;

/** Every 15 minutes: tells admins when their organization reaches 80 % or all of a limit. */
final class SendQuotaAlertsCommand extends Command
{
    protected $signature = 'platform:quotas:alerts';

    protected $description = 'Tell organizations nearing or at a limit';

    public function handle(QuotaAlerts $alerts): int
    {
        $this->info("Sent {$alerts->run()} notices.");

        return self::SUCCESS;
    }
}
