<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Catalog\Application\CatalogSync;
use Modules\Infrastructure\Application\Connections;
use Modules\Infrastructure\Domain\Connection;
use Modules\Infrastructure\Domain\Provider;
use Tests\TestCase;

pest()->extend(TestCase::class)->use(RefreshDatabase::class)->in('Feature');

/**
 * The simulated cloud's catalogue, as staff would set it up: a CloudStack connection (simulator) checked in its parent
 * domain, its zones imported as regions, then the sync (templates, sizes, network offerings).
 *
 * @return array{regions: int, regions_sync: int, images: int, sizes: int, network_offerings: int, missing: int}
 */
function importCatalog(): array
{
    $connection = Connection::query()->firstOrCreate(['code' => 'sim'], ['name' => 'Simulated CloudStack', 'simulated' => true,
        'provider_id' => Provider::query()->where('code', 'cloudstack')->value('id'), 'parent_domain_id' => 'sim-domain-root',
        'services' => ['virtual_machines', 'vm_snapshots', 'ssh_keys', 'user_data', 'password_reset', 'volumes', 'volume_snapshots', 'isolated_networks', 'public_ips']]);
    app(Connections::class)->check($connection->load('provider'));
    $added = app(CatalogSync::class)->import($connection);
    $synced = app(CatalogSync::class)->sync();

    return ['regions' => $added, 'regions_sync' => $synced['regions']] + $synced;
}
