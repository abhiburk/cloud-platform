<?php

declare(strict_types=1);

namespace Modules\Catalog\Console;

use Illuminate\Console\Command;
use Modules\Catalog\Application\CatalogSync;

/** Brings each region's images from its cloud, and sizes and network offerings (new ones arrive hidden). Regions are created by staff. */
final class SyncCatalogCommand extends Command
{
    protected $signature = 'platform:catalog:sync';

    protected $description = 'Bring images, sizes and network offerings from the clouds into the catalog (regions are created by staff)';

    public function handle(CatalogSync $sync): int
    {
        $count = $sync->sync();
        $this->info("New: {$count['images']} images, {$count['sizes']} sizes, {$count['network_offerings']} network offerings. No longer offered by the provider: {$count['missing']}.");

        return self::SUCCESS;
    }
}
