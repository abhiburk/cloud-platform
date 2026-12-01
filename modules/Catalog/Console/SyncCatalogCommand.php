<?php

declare(strict_types=1);

namespace Modules\Catalog\Console;

use Illuminate\Console\Command;
use Modules\Catalog\Application\CatalogSync;

/** Copies regions, images and sizes from the cloud provider (new ones arrive hidden). */
final class SyncCatalogCommand extends Command
{
    protected $signature = 'platform:catalog:sync';

    protected $description = 'Copy regions, images and sizes from the cloud provider into the catalog';

    public function handle(CatalogSync $sync): int
    {
        $count = $sync->sync();
        $this->info("New: {$count['regions']} regions, {$count['images']} images, {$count['sizes']} sizes, {$count['network_offerings']} network offerings. No longer offered by the provider: {$count['missing']}.");

        return self::SUCCESS;
    }
}
