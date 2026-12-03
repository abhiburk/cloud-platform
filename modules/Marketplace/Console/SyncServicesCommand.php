<?php

declare(strict_types=1);

namespace Modules\Marketplace\Console;

use Illuminate\Console\Command;
use Modules\Marketplace\Application\AccountServices;
use Modules\Marketplace\Application\OneTimeServices;
use Modules\Marketplace\Domain\ServiceOrder;
use Modules\Marketplace\Domain\ServiceSubscription;

/** Every minute: finishes account-service registrations and terminations a failed CloudBill call left open. */
final class SyncServicesCommand extends Command
{
    protected $signature = 'platform:services:sync';

    protected $description = 'Finish open CloudBill registrations and terminations of account services, and charges of done orders';

    public function handle(AccountServices $services, OneTimeServices $orders): int
    {
        $open = AccountServices::open(ServiceSubscription::query())->limit(500)->get();
        foreach ($open as $subscription) {
            $services->sync($subscription);
        }
        // One-time orders done but not yet charged (docs/ADDONS.md §3).
        $unpaid = ServiceOrder::query()->where('status', 'done')->whereNull('charged_at')->limit(500)->get();
        foreach ($unpaid as $order) {
            $orders->sync($order);
        }
        $this->info("Checked {$open->count()} services and {$unpaid->count()} orders.");

        return self::SUCCESS;
    }
}
