<?php

declare(strict_types=1);

namespace Modules\Notifications\Console;

use Illuminate\Console\Command;
use Modules\Notifications\Application\Announcements;

/** Sends announcement reminders that are due, and finishes any interrupted send (docs/PLATFORM_SETTINGS_PLAN.md §7). */
final class SendAnnouncementsCommand extends Command
{
    protected $signature = 'platform:announcements:send';

    protected $description = 'Send due announcement reminders and finish interrupted sends';

    public function handle(Announcements $announcements): int
    {
        $this->info($announcements->run().' sent.');

        return self::SUCCESS;
    }
}
