<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Catalog\Application\CatalogSync;
use Modules\Infrastructure\Domain\Cloud;
use Tests\TestCase;

pest()->extend(TestCase::class)->use(RefreshDatabase::class)->in('Feature');

/**
 * The simulated cloud's catalogue, as staff would set it up: a cloud connection, its places imported as regions,
 * then the sync (templates, sizes, network offerings).
 *
 * @return array{regions: int, regions_sync: int, images: int, sizes: int, network_offerings: int, missing: int}
 */
function importCatalog(): array
{
    $cloud = Cloud::query()->firstOrCreate(['name' => 'Simulated CloudStack'], ['type' => 'simulated']);
    $added = app(CatalogSync::class)->import($cloud);

    $synced = app(CatalogSync::class)->sync();

    return ['regions' => $added, 'regions_sync' => $synced['regions']] + $synced;
}
