<?php

declare(strict_types=1);

namespace Modules\ObjectStorage\Console;

use Illuminate\Console\Command;
use Modules\ObjectStorage\Application\BucketBilling;

/** Hourly: each bucket's stored GB for the hours not yet billed (docs/OBJECT_STORAGE.md). */
final class BillBucketsCommand extends Command
{
    protected $signature = 'platform:buckets:bill';

    protected $description = 'Send buckets\' stored GB-hours to CloudBill';

    public function handle(BucketBilling $billing): int
    {
        $this->info($billing->run().' bucket-hour(s) sent.');

        return self::SUCCESS;
    }
}
