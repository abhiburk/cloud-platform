<?php

declare(strict_types=1);

namespace Modules\Catalog\Application;

use Modules\Billing\Application\Prices;
use Modules\Billing\Domain\BillingProfile;
use Modules\Catalog\Domain\Extra;
use Modules\Catalog\Domain\Image;
use Modules\Catalog\Domain\Region;
use Modules\Catalog\Domain\Size;
use Modules\Organizations\Domain\Organization;

/**
 * What an organization can choose: enabled regions, the images enabled in them (grouped by name, with the image id in
 * each region) and enabled sizes with CloudBill's price for this organization's billing account. A size CloudBill
 * can't price for the account is left out rather than shown without a price.
 */
final readonly class CustomerCatalog
{
    public function __construct(private Prices $prices) {}

    /** @return array<string, mixed> */
    public function for(Organization $organization): array
    {
        $regions = Region::query()->offered()->orderBy('sort')->orderBy('name')->get();
        $images = Image::query()->offered()->whereIn('region_id', $regions->modelKeys())->orderBy('sort')->orderBy('name')->get();
        $sizes = Size::query()->offered()->orderBy('sort')->orderBy('cpu')->orderBy('memory_mb')->get();

        $extras = Extra::query()->where('is_enabled', true)->orderBy('name')->get();

        $profile = BillingProfile::query()->where('organization_id', $organization->id)->first();
        $references = [];
        foreach ([...$sizes, ...$extras] as $item) {
            if (($reference = $item->priceReference()) !== null) {
                $references[$item->id] = $reference;
            }
        }
        $priced = $profile === null ? [] : $this->prices->quote($profile, $references);

        $grouped = [];
        foreach ($images as $image) {
            $grouped[$image->name] ??= ['name' => $image->name, 'os_family' => $image->os_family, 'min_disk_gb' => $image->min_disk_gb, 'regions' => []];
            $grouped[$image->name]['regions'][] = ['region_id' => $image->region_id, 'image_id' => $image->id];
        }

        return [
            'object' => 'catalog',
            'currency' => $profile?->currency,
            'prices_available' => $profile?->isSetUp() === true,
            'regions' => array_values($regions->map(static fn (Region $r): array => ['id' => $r->id, 'code' => $r->code, 'name' => $r->name, 'location' => $r->location])->all()),
            'images' => array_values($grouped),
            'sizes' => array_values($sizes->filter(static fn (Size $s): bool => isset($priced[$s->id]))->map(static fn (Size $s): array => [
                'id' => $s->id, 'code' => $s->code, 'name' => $s->name, 'cpu' => $s->cpu, 'memory_mb' => $s->memory_mb, 'disk_gb' => $s->disk_gb,
                'price' => $priced[$s->id] + ['excludes_tax' => true],
            ])->all()),
            'extras' => array_values($extras->filter(static fn (Extra $e): bool => isset($priced[$e->id]))->map(static fn (Extra $e): array => [
                'code' => $e->code, 'name' => $e->name, 'description' => $e->description, 'price' => $priced[$e->id] + ['excludes_tax' => true],
            ])->all()),
        ];
    }
}
