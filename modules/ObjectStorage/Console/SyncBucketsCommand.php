<?php

declare(strict_types=1);

namespace Modules\ObjectStorage\Console;

use Illuminate\Console\Command;
use Modules\ObjectStorage\Application\Buckets;

/** Every minute: finishes buckets being made; hourly (--sizes): reads every bucket's size (docs/OBJECT_STORAGE.md). */
final class SyncBucketsCommand extends Command
{
    protected $signature = 'platform:buckets:sync {--sizes : Read every bucket\'s size now}';

    protected $description = 'Keep buckets in step with the object store';

    public function handle(Buckets $buckets): int
    {
        $this->info($buckets->refreshAll((bool) $this->option('sizes')).' bucket(s) looked at.');

        return self::SUCCESS;
    }
}
