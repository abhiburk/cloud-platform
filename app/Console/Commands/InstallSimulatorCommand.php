<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Filament\Support\ProductAvailability;
use Illuminate\Console\Command;
use Modules\Catalog\Application\CatalogSync;
use Modules\Catalog\Domain\Extra;
use Modules\Catalog\Domain\Image;
use Modules\Catalog\Domain\NetworkOffering;
use Modules\Catalog\Domain\Region;
use Modules\Catalog\Domain\Size;
use Modules\Infrastructure\Application\Connections;
use Modules\Infrastructure\Domain\Connection;
use Modules\Infrastructure\Domain\Provider;
use Modules\Infrastructure\Simulated\SimulatedCatalog;
use Modules\Kubernetes\Application\KubernetesVersions;
use Modules\Kubernetes\Domain\KubernetesVersion;

/**
 * Development: a simulated CloudStack (kept in this database, jobs finish after a few seconds) as a connection with
 * its own regions, offered with the plans, storage classes, network types and images you already sell, and its
 * Kubernetes version offered. Lets you try everything, Kubernetes included, without a real cloud. Rerunnable.
 */
final class InstallSimulatorCommand extends Command
{
    protected $signature = 'platform:simulator:install';

    protected $description = 'Development: add a simulated CloudStack with its regions, mapped to your existing products';

    public function handle(SimulatedCatalog $catalog, Connections $connections, CatalogSync $sync, KubernetesVersions $versions): int
    {
        if (app()->isProduction()) {
            $this->error('Not in production: the simulator is for development and tests.');

            return self::FAILURE;
        }
        $catalog->seed();
        $connection = Connection::query()->firstOrCreate(['code' => 'sim'], ['name' => 'Simulated CloudStack', 'simulated' => true,
            'provider_id' => Provider::query()->where('code', 'cloudstack')->value('id'), 'parent_domain_id' => 'sim-domain-root',
            'services' => ['virtual_machines', 'vm_snapshots', 'ssh_keys', 'user_data', 'password_reset', 'console', 'affinity_groups', 'volumes', 'volume_snapshots', 'isolated_networks',
                'egress_rules', 'public_ips', 'static_nat', 'port_forwarding', 'firewall_rules', 'load_balancers', 'kubernetes', 'object_storage']]);
        // Services added in later releases join an existing simulated connection.
        $connection->forceFill(['services' => array_values(array_unique([...$connection->services, 'kubernetes', 'object_storage']))])->save();
        if (! $connections->check($connection->load('provider'))) {
            $this->error('The simulated connection did not check out: '.$connection->refresh()->last_error);

            return self::FAILURE;
        }
        $sync->import($connection);
        $regions = Region::query()->where('connection_id', $connection->id)->get();
        foreach ($regions as $region) {
            $region->update(['name' => str_starts_with($region->name, 'Simulated') ? $region->name : "Simulated {$region->name}", 'is_enabled' => true]);
        }
        $sync->importNetworkTypes($connection);
        $sync->importImages($connection);
        // Your products, in the simulated regions where the simulator has a matching offering.
        $mapped = 0;
        foreach ([Size::query()->where('is_enabled', true)->get(), Extra::query()->where('kind', Extra::VOLUME)->where('is_enabled', true)->get(),
            NetworkOffering::query()->where('is_enabled', true)->get(), Image::query()->where('is_enabled', true)->get()] as $products) {
            foreach ($products as $product) {
                foreach ($regions as $region) {
                    $mapped += ProductAvailability::of($product)->suggest($region->id);
                }
            }
        }
        $versions->sync($connection);
        KubernetesVersion::query()->where('connection_id', $connection->id)->whereNull('missing_at')->update(['is_enabled' => true]);

        $this->info("Simulated CloudStack ready: regions {$regions->pluck('name')->join(', ')}; {$mapped} product mapping(s) added; Kubernetes "
            .KubernetesVersion::query()->where('connection_id', $connection->id)->pluck('name')->join(', ').' offered.');
        $this->line('Jobs finish after '.config('infrastructure.simulated.job_seconds').' s (SIMULATED_CLOUDSTACK_JOB_SECONDS). Turn the regions off in Products → Regions when done.');

        return self::SUCCESS;
    }
}
