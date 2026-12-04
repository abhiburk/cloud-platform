<?php

declare(strict_types=1);

namespace Modules\Catalog\Console;

use Illuminate\Console\Command;
use Modules\Billing\CloudBill\CloudBillClient;
use Modules\Catalog\Application\CatalogPublisher;

/** Publishes the catalog to CloudBill (what changed; --all: everything), retrying earlier failures. */
final class PublishCatalogCommand extends Command
{
    protected $signature = 'platform:catalog:publish {--all : Send every offering again, changed or not}';

    protected $description = 'Publish the platform\'s services and offerings to CloudBill (CloudBill prices them)';

    public function handle(CatalogPublisher $publisher, CloudBillClient $cloudBill): int
    {
        if (! $cloudBill->isConfigured()) {
            $this->warn('CloudBill is not configured.');

            return self::SUCCESS;
        }
        $r = $publisher->publishAll((bool) $this->option('all'));
        $this->info("Published {$r['published']}, unchanged {$r['unchanged']}, retired {$r['retired']}, failed {$r['failed']}.");

        return $r['failed'] === 0 ? self::SUCCESS : self::FAILURE;
    }
}
