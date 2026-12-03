<?php

declare(strict_types=1);

namespace Modules\Marketplace\Console;

use Illuminate\Console\Command;
use Modules\Marketplace\Application\AccountServices;
use Modules\Marketplace\Domain\ServiceSubscription;

/** Every minute: finishes account-service registrations and terminations a failed CloudBill call left open. */
final class SyncServicesCommand extends Command
{
    protected $signature = 'platform:services:sync';

    protected $description = 'Finish open CloudBill registrations and terminations of account services';

    public function handle(AccountServices $services): int
    {
        $open = AccountServices::open(ServiceSubscription::query())->limit(500)->get();
        foreach ($open as $subscription) {
            $services->sync($subscription);
        }
        $this->info("Checked {$open->count()} services.");

        return self::SUCCESS;
    }
}
