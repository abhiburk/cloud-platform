<?php

declare(strict_types=1);

namespace Modules\Catalog\Application;

use Illuminate\Support\Facades\DB;
use Modules\Catalog\Domain\Image;
use Modules\Catalog\Domain\NetworkOffering;
use Modules\Catalog\Domain\Region;
use Modules\Catalog\Domain\Size;
use Modules\Infrastructure\Contracts\CloudProvider;

/**
 * Copies zones, templates and compute offerings from the cloud provider. New items arrive hidden (staff enable and,
 * for sizes, price them); specs follow the provider; names staff changed are kept; items the provider dropped are
 * marked missing and hidden, never deleted.
 */
final readonly class CatalogSync
{
    public function __construct(private CloudProvider $provider) {}

    /** @return array{regions: int, images: int, sizes: int, network_offerings: int, missing: int} new items, and items newly missing */
    public function sync(): array
    {
        $zones = $this->provider->zones();
        $templates = [];
        foreach ($zones as $zone) {
            $templates[$zone->id] = $this->provider->templates($zone->id);
        }
        $offerings = $this->provider->computeOfferings();
        $networkOfferings = $this->provider->networkOfferings();

        return DB::transaction(function () use ($zones, $templates, $offerings, $networkOfferings): array {
            $count = ['regions' => 0, 'images' => 0, 'sizes' => 0, 'network_offerings' => 0, 'missing' => 0];
            $now = now();
            $seenRegions = [];
            foreach ($zones as $zone) {
                $region = Region::query()->firstOrNew(['provider_zone_id' => $zone->id]);
                $count['regions'] += $region->exists ? 0 : 1;
                $region->fill(['code' => $zone->code, 'missing_at' => null] + ($region->exists ? [] : ['name' => $zone->name]))->save();
                $seenRegions[] = $region->id;

                $seenImages = [];
                foreach ($templates[$zone->id] as $template) {
                    $image = Image::query()->firstOrNew(['region_id' => $region->id, 'provider_template_id' => $template->id]);
                    $count['images'] += $image->exists ? 0 : 1;
                    $image->fill(['os_family' => $template->osFamily, 'min_disk_gb' => $template->minDiskGb, 'missing_at' => null] + ($image->exists ? [] : ['name' => $template->name]))->save();
                    $seenImages[] = $image->id;
                }
                $count['missing'] += Image::query()->where('region_id', $region->id)->whereNotIn('id', $seenImages)->whereNull('missing_at')->update(['missing_at' => $now, 'is_enabled' => false]);
            }
            $count['missing'] += Region::query()->whereNotIn('id', $seenRegions)->whereNull('missing_at')->update(['missing_at' => $now, 'is_enabled' => false]);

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
