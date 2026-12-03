<?php

declare(strict_types=1);

namespace Modules\Catalog\Application;

use Illuminate\Support\Facades\DB;
use Modules\Catalog\Domain\Image;
use Modules\Catalog\Domain\NetworkOffering;
use Modules\Catalog\Domain\Region;
use Modules\Catalog\Domain\Size;
use Modules\Infrastructure\Application\Connections;
use Modules\Infrastructure\Contracts\CloudProvider;
use Modules\Infrastructure\Domain\Connection;

/**
 * Brings each region's templates from its cloud, and compute and network offerings from the configured cloud. New items arrive hidden (staff enable and,
 * for sizes, price them); specs follow the provider; names staff changed are kept; items the provider dropped are
 * marked missing and hidden, never deleted.
 */
final readonly class CatalogSync
{
    public function __construct(private CloudProvider $provider, private Connections $connections) {}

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

    /** @return array{regions: int, images: int, sizes: int, network_offerings: int, missing: int} new items, and items newly missing */
    public function sync(): array
    {
        // Regions are created by staff (ADMIN_PLAN §3); for each, its cloud's place and templates. A cloud without a
        // connector, or one that cannot be reached, is skipped (its regions keep what they had).
        $places = [];
        $templates = [];
        foreach (Region::query()->whereNull('missing_at')->get() as $region) {
            $connection = Connection::query()->with('provider')->whereKey($region->connection_id)->first();
            if ($connection === null || $connection->status !== 'connected') {
                continue;
            }
            $connector = $this->connections->for($connection);
            $places[$connection->id] ??= array_map(static fn ($zone): string => $zone->id, $connector->zones());
            $templates[$region->id] = in_array($region->provider_zone_id, $places[$connection->id], true) ? $connector->templates($region->provider_zone_id) : null;
        }
        // shortcut: sizes and network offerings still come from the configured cloud until plans (A5) and networks (A7) are per region.
        $offerings = $this->provider->computeOfferings();
        $networkOfferings = $this->provider->networkOfferings();

        return DB::transaction(function () use ($templates, $offerings, $networkOfferings): array {
            $count = ['regions' => 0, 'images' => 0, 'sizes' => 0, 'network_offerings' => 0, 'missing' => 0];
            $now = now();
            foreach ($templates as $regionId => $list) {
                if ($list === null) {   // the cloud no longer has this region's place
                    $count['missing'] += Region::query()->whereKey($regionId)->whereNull('missing_at')->update(['missing_at' => $now, 'is_enabled' => false]);

                    continue;
                }
                $seenImages = [];
                foreach ($list as $template) {
                    $image = Image::query()->firstOrNew(['region_id' => $regionId, 'provider_template_id' => $template->id]);
                    $count['images'] += $image->exists ? 0 : 1;
                    $image->fill(['os_family' => $template->osFamily, 'min_disk_gb' => $template->minDiskGb, 'missing_at' => null] + ($image->exists ? [] : ['name' => $template->name]))->save();
                    $seenImages[] = $image->id;
                }
                $count['missing'] += Image::query()->where('region_id', $regionId)->whereNotIn('id', $seenImages)->whereNull('missing_at')->update(['missing_at' => $now, 'is_enabled' => false]);
            }

            $seenSizes = [];
            foreach ($offerings as $offering) {
                $size = Size::query()->firstOrNew(['provider_offering_id' => $offering->id]);
                $count['sizes'] += $size->exists ? 0 : 1;
                $size->fill(['code' => $offering->code, 'cpu' => $offering->cpu, 'memory_mb' => $offering->memoryMb, 'disk_gb' => $offering->diskGb, 'missing_at' => null]
                    + ($size->exists ? [] : ['name' => $offering->name, 'sort' => $offering->cpu * 100000 + $offering->memoryMb]))->save();
                $seenSizes[] = $size->id;
            }
            $count['missing'] += Size::query()->whereNotIn('id', $seenSizes)->whereNull('missing_at')->update(['missing_at' => $now, 'is_enabled' => false]);

            $seenNetworks = [];
            foreach ($networkOfferings as $offering) {
                $model = NetworkOffering::query()->firstOrNew(['provider_offering_id' => $offering->id]);
                $count['network_offerings'] += $model->exists ? 0 : 1;
                $model->fill(['code' => $offering->code, 'services' => $offering->services, 'egress_default_allow' => $offering->egressDefaultAllow, 'missing_at' => null]
                    + ($model->exists ? [] : ['name' => $offering->name, 'description' => $offering->description]))->save();
                $seenNetworks[] = $model->id;
            }
            $count['missing'] += NetworkOffering::query()->whereNotIn('id', $seenNetworks)->whereNull('missing_at')->update(['missing_at' => $now, 'is_enabled' => false]);

            return $count;
        });
    }
}
