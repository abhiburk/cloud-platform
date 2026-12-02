<?php

declare(strict_types=1);

namespace Modules\Billing\Console;

use Illuminate\Console\Command;
use Modules\Billing\Application\RenewalReminders;

/** Daily: tells billing members about fixed terms renewing in the next 7 days. */
final class SendRenewalRemindersCommand extends Command
{
    protected $signature = 'platform:billing:renewal-reminders';

    protected $description = 'Remind billing members of fixed terms renewing soon';

    public function handle(RenewalReminders $reminders): int
    {
        $this->info("Reminded {$reminders->run()} organizations.");

        return self::SUCCESS;
    }
}
