<?php

declare(strict_types=1);

use App\Filament\Support\ProductAvailability;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Modules\Catalog\Application\CatalogSync;
use Modules\Catalog\Domain\Extra;
use Modules\Catalog\Domain\PlanTier;
use Modules\Infrastructure\Application\Connections;
use Modules\Infrastructure\Domain\Connection;
use Modules\Infrastructure\Domain\Provider;
use Tests\TestCase;

pest()->extend(TestCase::class)->use(RefreshDatabase::class)->in('Feature');

/**
 * The simulated cloud's catalogue, as staff would set it up: a CloudStack connection (simulator) checked in its parent
 * domain, its zones imported as regions, its compute offerings imported as plans (General purpose › Regular), then the
 * sync (templates, network offerings).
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
    $plans = app(CatalogSync::class)->importPlans($connection, PlanTier::query()->whereHas('category', fn ($q) => $q->where('name', 'General purpose'))->where('name', 'Regular')->firstOrFail());
    $images = app(CatalogSync::class)->importImages($connection);
    $networkTypes = app(CatalogSync::class)->importNetworkTypes($connection);
    $synced = app(CatalogSync::class)->sync();
    foreach (Extra::query()->where('kind', Extra::VOLUME)->get() as $class) {   // storage classes: the simulator's SSD offering, as staff would map it
        ProductAvailability::storageClass($class)->suggest();
    }

    return ['regions' => $added, 'regions_sync' => $synced['regions'], 'images' => $images, 'sizes' => $plans, 'network_offerings' => $networkTypes, 'missing' => $synced['missing']];
}

/**
 * CloudBill has prices for these offerings (Offering prices, CloudBill ADR-0064): what the admin reads to show a product
 * as priced and let it be offered. `[code => options]`, or a list of codes priced hourly.
 *
 * @param  array<int|string, string|list<string>>  $offerings
 */
function pricedInCloudBill(array $offerings): void
{
    $priced = [];
    foreach ($offerings as $code => $options) {
        is_int($code) ? $priced[(string) $options] = ['Hourly'] : $priced[$code] = (array) $options;
    }
    Cache::put('prices.priced-offerings', $priced, 60);
    Cache::put('prices.priced-books', array_map(static fn (): array => ['Default'], $priced), 60);
}
