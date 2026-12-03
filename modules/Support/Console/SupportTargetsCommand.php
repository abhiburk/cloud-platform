<?php

declare(strict_types=1);

namespace Modules\Support\Console;

use Illuminate\Console\Command;
use Modules\Support\Application\SupportNotices;
use Modules\Support\Domain\Ticket;

/** Every five minutes: tells staff once when a ticket's answer is due within 30 minutes, and once when it is overdue. */
final class SupportTargetsCommand extends Command
{
    protected $signature = 'platform:support:targets';

    protected $description = 'Tell staff about tickets whose response target is near or missed';

    public function handle(SupportNotices $notices): int
    {
        $soon = Ticket::query()->with('organization')->where('status', 'open')->whereNull('due_soon_noticed_at')->whereNull('overdue_noticed_at')
            ->whereBetween('respond_by', [now(), now()->addMinutes(30)])->limit(200)->get();
        foreach ($soon as $ticket) {
            $ticket->forceFill(['due_soon_noticed_at' => now()])->save();
            $notices->dueSoon($ticket);
        }
        $late = Ticket::query()->with('organization')->where('status', 'open')->whereNull('overdue_noticed_at')->where('respond_by', '<', now())->limit(200)->get();
        foreach ($late as $ticket) {
            $ticket->forceFill(['overdue_noticed_at' => now()])->save();
            $notices->overdue($ticket);
        }
        $this->info("Due soon: {$soon->count()}, overdue: {$late->count()}.");

        return self::SUCCESS;
    }
}
