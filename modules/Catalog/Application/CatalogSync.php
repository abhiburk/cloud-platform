<?php

declare(strict_types=1);

namespace Modules\Catalog\Application;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Catalog\Domain\Image;
use Modules\Catalog\Domain\NetworkOffering;
use Modules\Catalog\Domain\OperatingSystem;
use Modules\Catalog\Domain\PlanTier;
use Modules\Catalog\Domain\ProductOffering;
use Modules\Catalog\Domain\Region;
use Modules\Catalog\Domain\Size;
use Modules\Infrastructure\Application\Connections;
use Modules\Infrastructure\Contracts\InventoryItem;
use Modules\Infrastructure\Contracts\InventoryKind;
use Modules\Infrastructure\Domain\Connection;

/**
 * Checks each region's place in its cloud (a dropped zone hides its region). Plans, images and network types are the
 * tenant's: Import as plans / Import images / Import network types start them, hidden, from a connection; their region rows show when the cloud drops what they use. Nothing is deleted.
 */
final readonly class CatalogSync
{
    public function __construct(private Connections $connections) {}

    /**
     * Import from cloud: a hidden region for each of the cloud's places that is not a region yet, named after it, so
     * a first setup needs no typing. Staff then rename, set the country and offer each one.
     */
    public function import(Connection $connection): int
    {
        $known = Region::query()->where('connection_id', $connection->id)->pluck('provider_zone_id')->all();
        $added = 0;
        foreach ($this->connections->for($connection)->zones() as $zone) {
            if (in_array($zone->id, $known, true)) {
                continue;
            }
            $code = Region::query()->where('code', $zone->code)->exists() ? "{$zone->code}-".substr($connection->id, -4) : $zone->code;
            Region::query()->create(['connection_id' => $connection->id, 'provider_zone_id' => $zone->id, 'code' => $code, 'name' => $zone->name, 'is_enabled' => false]);
            $added++;
        }

        return $added;
    }

    /**
     * Import as plans: a hidden plan (in the given tier) for each fixed compute offering of the connection that no plan
     * uses yet, mapped in every region of that connection. Staff then price, rename and offer them.
     */
    public function importPlans(Connection $connection, PlanTier $tier): int
    {
        $regions = Region::query()->where('connection_id', $connection->id)->pluck('id');
        $used = ProductOffering::query()->where('product_type', ProductOffering::PLAN)->whereIn('region_id', $regions)->pluck('offering_id')->all();
        $added = 0;
        foreach ($this->connections->for($connection)->computeOfferings() as $offering) {
            if (in_array($offering->id, $used, true)) {
                continue;
            }
            $code = Size::query()->where('code', $offering->code)->exists() ? "{$offering->code}-".substr($connection->id, -4) : $offering->code;
            $plan = Size::query()->create(['tier_id' => $tier->id, 'code' => $code, 'name' => $offering->name, 'cpu' => $offering->cpu, 'memory_mb' => $offering->memoryMb,
                'disk_gb' => $offering->diskGb, 'sort' => $offering->cpu * 100000 + $offering->memoryMb, 'is_enabled' => false]);
            foreach ($regions as $region) {
                ProductOffering::query()->create(['product_type' => ProductOffering::PLAN, 'product_id' => $plan->id, 'region_id' => $region, 'offering_id' => $offering->id, 'details' => ['name' => $offering->name]]);
            }
            $added++;
        }

        return $added;
    }

    /**
     * Import images: for each template in the zones of the connection's regions, the image of that name (a new hidden
     * one, OS and version read from the name) with that template in the region, unless the image has one there.
     */
    public function importImages(Connection $connection): int
    {
        $connector = $this->connections->for($connection);
        $added = 0;
        // Customers' own templates (docs/IMAGES.md) are the cloud's too: never imported into the public catalog.
        $private = ProductOffering::query()->where('product_type', ProductOffering::IMAGE)->whereIn('product_id', Image::query()->whereNotNull('organization_id')->select('id'))->pluck('offering_id')->all();
        foreach (Region::query()->where('connection_id', $connection->id)->get() as $region) {
            foreach ($connector->templates($region->provider_zone_id) as $template) {
                if (in_array($template->id, $private, true)) {
                    continue;
                }
                $image = Image::query()->public()->firstOrNew(['name' => $template->name]);
                if (! $image->exists) {
                    preg_match('/^(.*?)\s+(\d.*)$/', $template->name, $m);
                    $os = OperatingSystem::query()->firstOrCreate(['name' => $m[1] ?? $template->name], ['family' => $template->osFamily, 'sort' => 100]);
                    $image->fill(['operating_system_id' => $os->id, 'os_family' => $template->osFamily, 'os_name' => $os->name, 'os_version' => $m[2] ?? null,
                        'min_disk_gb' => $template->minDiskGb, 'is_enabled' => false])->save();
                    $added++;
                }
                if ($image->offeringIn($region->id) === null) {
                    ProductOffering::query()->create(['product_type' => ProductOffering::IMAGE, 'product_id' => $image->id, 'region_id' => $region->id,
                        'offering_id' => $template->id, 'details' => ['name' => $template->name]]);
                }
            }
        }

        return $added;
    }

    /**
     * Import network types: a hidden type for each isolated network offering of the connection that no type uses yet in
     * its regions, mapped in every region of the connection (docs/ADMIN_PLAN.md S3e). Staff then price and offer them.
     */
    public function importNetworkTypes(Connection $connection): int
    {
        $regions = Region::query()->where('connection_id', $connection->id)->pluck('id');
        $used = ProductOffering::query()->where('product_type', ProductOffering::NETWORK_TYPE)->whereIn('region_id', $regions)->pluck('offering_id')->all();
        $added = 0;
        foreach ($this->connections->for($connection)->networkOfferings() as $offering) {
            if (in_array($offering->id, $used, true)) {
                continue;
            }
            $code = NetworkOffering::query()->where('code', $offering->code)->exists() ? "{$offering->code}-".substr($connection->id, -4) : $offering->code;
            $type = NetworkOffering::query()->create(['code' => $code, 'name' => $offering->name, 'description' => $offering->description, 'services' => $offering->services,
                'egress_default_allow' => $offering->egressDefaultAllow, 'is_enabled' => false]);
            foreach ($regions as $region) {
                ProductOffering::query()->create(['product_type' => ProductOffering::NETWORK_TYPE, 'product_id' => $type->id, 'region_id' => $region, 'offering_id' => $offering->id, 'details' => ['name' => $offering->name]]);
            }
            $added++;
        }
        // L2 offerings, shared networks staff created, and VPC offerings, for the services the connection provides.
        $sources = array_filter([
            NetworkOffering::L2 => $connection->offers('l2_networks') ? array_filter($this->connections->inventory($connection, InventoryKind::NetworkOfferings), static fn ($o): bool => strcasecmp((string) ($o->details['Type'] ?? ''), 'L2') === 0) : [],
            NetworkOffering::SHARED => $connection->offers('shared_networks') ? $this->connections->inventory($connection, InventoryKind::SharedNetworks) : [],
            NetworkOffering::VPC => $connection->offers('vpc') ? $this->connections->inventory($connection, InventoryKind::VpcOfferings) : [],
        ]);
        foreach ($sources as $kind => $items) {
            $added += $this->importKind($connection, array_values(array_map(strval(...), $regions->all())), array_values(array_map(strval(...), $used)), $kind, $items);
        }

        return $added;
    }

    /**
     * @param  list<string>  $regions
     * @param  list<string>  $used
     * @param  array<int, InventoryItem>  $items
     */
    private function importKind(Connection $connection, array $regions, array $used, string $kind, array $items): int
    {
        $added = 0;
        $descriptions = ['l2' => 'A plain layer-2 network: no router or DHCP; you address your machines.', 'shared' => 'A network shared with other customers; machines get addresses from its range.', 'vpc' => 'A virtual private cloud with tiers.'];
        foreach ($items as $offering) {
            if (in_array($offering->id, $used, true)) {
                continue;
            }
            $slug = Str::slug($offering->name);
            $code = NetworkOffering::query()->where('code', $slug)->exists() ? "{$slug}-".substr($connection->id, -4) : $slug;
            $type = NetworkOffering::query()->create(['kind' => $kind, 'code' => $code, 'name' => $offering->name, 'description' => $descriptions[$kind] ?? null,
                'services' => array_values(array_filter(array_map('trim', explode(',', (string) ($offering->details['Services'] ?? ''))))), 'egress_default_allow' => true, 'is_enabled' => false]);
            foreach ($kind === NetworkOffering::SHARED ? $this->regionsInZone($connection, $regions, (string) ($offering->details['Zone'] ?? '')) : $regions as $region) {
                ProductOffering::query()->create(['product_type' => ProductOffering::NETWORK_TYPE, 'product_id' => $type->id, 'region_id' => $region, 'offering_id' => $offering->id, 'details' => ['name' => $offering->name]]);
            }
            $added++;
        }

        return $added;
    }

    /**
     * The connection's regions on the zone of this name (a shared network belongs to one zone).
     *
     * @param  list<string>  $regions
     * @return list<string>
     */
    private function regionsInZone(Connection $connection, array $regions, string $zoneName): array
    {
        $zoneIds = array_map(static fn ($z): string => $z->id, array_filter($this->connections->inventory($connection, InventoryKind::Zones), static fn ($z): bool => $z->name === $zoneName));

        return array_values(Region::query()->whereIn('id', $regions)->whereIn('provider_zone_id', $zoneIds)->pluck('id')->all());
    }

    /** @return array{regions: int, images: int, sizes: int, network_offerings: int, missing: int} new items, and items newly missing */
    public function sync(): array
    {
        // Regions are created by staff (ADMIN_PLAN §3); for each, whether its cloud still has its place. A cloud without
        // a connector, or one that cannot be reached, is skipped. Images (S3c) and plans (S3a) are the tenant's: the
        // Import actions start them, as do network types; their region rows show when the cloud drops what they use.
        $places = [];
        $present = [];
        foreach (Region::query()->whereNull('missing_at')->get() as $region) {
            $connection = Connection::query()->with('provider')->whereKey($region->connection_id)->first();
            if ($connection === null || $connection->status !== 'connected') {
                continue;
            }
            $connector = $this->connections->for($connection);
            $places[$connection->id] ??= array_map(static fn ($zone): string => $zone->id, $connector->zones());
            $present[$region->id] = in_array($region->provider_zone_id, $places[$connection->id], true) ? [] : null;
        }

        return DB::transaction(function () use ($present): array {
            $count = ['regions' => 0, 'images' => 0, 'sizes' => 0, 'network_offerings' => 0, 'missing' => 0];
            $now = now();
            foreach ($present as $regionId => $list) {
                if ($list === null) {   // the cloud no longer has this region's place
                    $count['missing'] += Region::query()->whereKey($regionId)->whereNull('missing_at')->update(['missing_at' => $now, 'is_enabled' => false]);
                }
            }

            return $count;
        });
    }
}
