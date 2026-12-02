<?php

declare(strict_types=1);

namespace Modules\Network\Console;

use Illuminate\Console\Command;
use Modules\Network\Application\Networks;
use Modules\Network\Domain\Network;
use Throwable;

/** Every minute: notices networks implemented by a machine or deleted, and finishes open CloudBill calls. */
final class SyncNetworksCommand extends Command
{
    protected $signature = 'platform:networks:sync';

    protected $description = 'Follow network state and finish open CloudBill registrations and terminations';

    public function handle(Networks $networks): int
    {
        $open = Network::query()->where(fn ($q) => $q->whereIn('status', ['allocated', 'deleting'])
            ->orWhere(fn ($q) => $q->whereNotNull('implemented_at')->whereNull('billed_at'))
            ->orWhere(fn ($q) => $q->where('status', 'deleted')->whereNotNull('billed_at')->whereNull('billing_ended_at')))->limit(500)->get();
        foreach ($open as $network) {
            try {
                $networks->refresh($network);
            } catch (Throwable $exception) {
                report($exception);
            }
        }
        $switched = $networks->runBillingSwitches();   // billing changes scheduled for the end of a term
        $this->info("Checked {$open->count()} networks; {$switched} billing changes made.");

        return self::SUCCESS;
    }
}
