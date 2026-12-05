<?php

declare(strict_types=1);

namespace Modules\Catalog\Application;

use Illuminate\Support\Facades\Storage;
use Modules\Billing\Application\Commitments;
use Modules\Billing\Application\PriceReference;
use Modules\Billing\Application\Prices;
use Modules\Billing\Domain\BillingProfile;
use Modules\Catalog\Domain\BillingCycle;
use Modules\Catalog\Domain\Extra;
use Modules\Catalog\Domain\Image;
use Modules\Catalog\Domain\NetworkOffering;
use Modules\Catalog\Domain\ProductOffering;
use Modules\Catalog\Domain\Region;
use Modules\Catalog\Domain\Size;
use Modules\Catalog\Domain\VolumePlan;
use Modules\Organizations\Domain\Organization;

/**
 * What an organization can choose: enabled regions, images enabled in them (grouped by name, with each region's image
 * id and the licence an image needs), and enabled sizes with CloudBill's price for this organization's billing
 * account at every billing cycle CloudBill can price (hourly, and CloudBill's recurring cycles: monthly, yearly, …). Anything CloudBill can't price is left
 * out rather than shown without a price: a size with no cycle, an image whose licence has none.
 */
final readonly class CustomerCatalog
{
    public function __construct(private Prices $prices) {}

    /** @return array<string, mixed> */
    public function for(Organization $organization): array
    {
        $regions = Region::query()->offered()->orderBy('sort')->orderBy('name')->get();
        $images = Image::query()->offered()->with(['licence', 'operatingSystem'])->get()
            // By OS, then newest version first (the first is shown as Latest).
            ->sort(fn (Image $a, Image $b): int => [$a->operatingSystem->sort ?? 99999, $a->os_name] <=> [$b->operatingSystem->sort ?? 99999, $b->os_name]
                ?: version_compare((string) $b->os_version, (string) $a->os_version) ?: strcmp($a->name, $b->name))->values();
        // Where each image has a template (docs/ADMIN_PLAN.md S3c), among the offered regions.
        $templates = ProductOffering::query()->where('product_type', ProductOffering::IMAGE)->whereIn('product_id', $images->modelKeys())->whereIn('region_id', $regions->modelKeys())
            ->get(['product_id', 'region_id'])->groupBy('product_id');
        $sizes = Size::query()->offered()->orderBy('sort')->orderBy('cpu')->orderBy('memory_mb')->get();
        $extras = Extra::query()->where('is_enabled', true)->orderBy('name')->get();
        $networkOfferings = NetworkOffering::query()->offered()->orderBy('sort')->orderBy('name')->get();

        $references = [];
        foreach ($sizes as $size) {
            foreach (BillingCycle::cases() as $cycle) {
                $this->add($references, "{$size->id}:{$cycle->value}", $size->reference($cycle));   // a custom plan: per vCPU
                $this->add($references, "{$size->id}:memory:{$cycle->value}", $size->memoryReference($cycle));   // and per GB of memory
            }
        }
        foreach ($networkOfferings as $offering) {
            foreach (BillingCycle::cases() as $cycle) {
                $this->add($references, "{$offering->id}:{$cycle->value}", $offering->reference($cycle));
            }
        }
        foreach ($extras as $extra) {
            foreach (BillingCycle::cases() as $cycle) {
                foreach ($extra->candidates($cycle, 1) as $i => $candidate) {
                    $this->add($references, "{$extra->id}:{$cycle->value}:{$i}", $candidate);
                }
            }
        }
        foreach ($extras->where('kind', Extra::ONE_TIME) as $extra) {
            $this->add($references, "{$extra->id}:once", $extra->priceReference());
        }
        $profile = BillingProfile::query()->where('organization_id', $organization->id)->first();
        $priced = $profile === null ? [] : $this->prices->quote($profile, $references);
        $at = static fn (string $id, array $cycles): array => array_combine(
            array_map(static fn (BillingCycle $c): string => $c->value, $cycles),
            array_map(static fn (BillingCycle $c): ?array => isset($priced["{$id}:{$c->value}"]) ? $priced["{$id}:{$c->value}"] + ['excludes_tax' => true] : null, $cycles),
        );

        // An option's price per unit (machine or vCPU) for each machine cycle: its first candidate CloudBill priced.
        $option = static function (Extra $e) use ($priced): array {
            $prices = [];
            foreach (BillingCycle::cases() as $c) {
                $prices[$c->value] = null;
                foreach (array_keys($e->candidates($c, 1)) as $i) {
                    if (isset($priced["{$e->id}:{$c->value}:{$i}"])) {
                        $prices[$c->value] = $priced["{$e->id}:{$c->value}:{$i}"] + ['excludes_tax' => true];
                        break;
                    }
                }
            }

            return $prices;
        };
        $licence = static fn (?Extra $e): ?array => $e === null ? null : ['code' => $e->code, 'name' => $e->name, 'per' => $e->quantity_basis, 'prices' => $option($e)];
        $grouped = [];
        foreach ($images as $image) {
            $needs = $image->licence_extra_id === null ? null : ($image->licence?->is_enabled ? $licence($image->licence) : false);
            if ($needs === false || ($needs !== null && array_filter($needs['prices']) === [])) {
                continue;   // its licence is not offered or not priced: it can't be billed
            }
            $grouped[$image->name] = ['name' => $image->name, 'os_family' => $image->os_family, 'os_name' => $image->operatingSystem->name ?? $image->os_name ?? $image->name, 'os_version' => $image->os_version,
                'icon_url' => $image->iconUrl(), 'min_disk_gb' => $image->min_disk_gb, 'licence' => $needs, 'access' => $image->access(),
                'regions' => array_values(($templates[$image->id] ?? collect())->map(fn (ProductOffering $t): array => ['region_id' => $t->region_id, 'image_id' => $image->id])->all())];
        }

        $commitments = app(Commitments::class);
        // Paying a long term monthly, by cycle, where it is priced and CloudBill has a commitment for it.
        $paidMonthly = static fn (?string $termOffering, array $prices): ?array => ($r = array_filter($commitments->rulesByCycle($termOffering) ?? [], static fn (string $c): bool => ($prices[$c] ?? null) !== null, ARRAY_FILTER_USE_KEY)) === [] ? null : $r;
        $offeredRegions = $regions->pluck('id')->all();
        $mapped = ProductOffering::query()->where('product_type', ProductOffering::PLAN)->whereIn('product_id', $sizes->pluck('id'))->get(['product_id', 'region_id'])
            ->groupBy('product_id')->map(fn ($rows): array => $rows->pluck('region_id')->all())->all();
        $sizeList = [];
        foreach ($sizes as $s) {
            $prices = $at($s->id, BillingCycle::cases());
            // A custom plan (docs/CUSTOM_COMPUTE.md): sold on the cycles both its parts are priced on.
            $memoryPrices = $s->is_custom ? $at("{$s->id}:memory", BillingCycle::cases()) : null;
            if ($memoryPrices !== null) {
                $prices = array_map(static fn (?array $p, ?array $m): ?array => $m === null ? null : $p, $prices, $memoryPrices);
                $prices = array_combine(array_map(static fn (BillingCycle $c): string => $c->value, BillingCycle::cases()), $prices);
            }
            if (array_filter($prices) === []) {
                continue;
            }
            // The regions where the plan has a compute offering (docs/ADMIN_PLAN.md S3a); none: not offered at all.
            $regionIds = array_values(array_intersect($mapped[$s->id] ?? [], $offeredRegions));
            if ($regionIds === []) {
                continue;
            }
            $sizeList[] = ['id' => $s->id, 'code' => $s->code, 'name' => $s->name, 'cpu' => $s->cpu, 'memory_mb' => $s->memory_mb, 'disk_gb' => $s->disk_gb, 'region_ids' => $regionIds,
                'prices' => $prices, 'price' => array_values(array_filter($prices))[0],
                // Yearly paid monthly on a custom plan: where both parts have it.
                'paid_monthly' => $s->is_custom ? (($r = array_intersect_key($paidMonthly($s->offeringCode(), $prices) ?? [], $paidMonthly(str_replace('.vcpu', '.memory', (string) $s->offeringCode()), $prices) ?? [])) === [] ? null : $r)
                    : $paidMonthly($s->offeringCode(), $prices),
                // A custom plan: prices above are per vCPU; these per GB of memory; and the limits.
                'custom' => ! $s->is_custom ? null : ['min_cpu' => $s->min_cpu, 'max_cpu' => $s->max_cpu, 'min_memory_gb' => $s->min_memory_gb, 'max_memory_gb' => $s->max_memory_gb,
                    'min_memory_per_cpu_gb' => $s->min_memory_per_cpu_gb, 'max_memory_per_cpu_gb' => $s->max_memory_per_cpu_gb, 'memory_prices' => $memoryPrices]];
        }

        return [
            'object' => 'catalog',
            'currency' => $profile?->currency,
            'prices_available' => $profile?->isSetUp() === true,
            'billing_cycles' => array_values(array_filter(array_map(static fn (BillingCycle $c): ?array => collect($sizeList)->contains(fn (array $s): bool => $s['prices'][$c->value] !== null)
                ? ['code' => $c->value, 'label' => $c->label(), 'unit' => $c->unit(), 'months' => $c->months(), 'payable_monthly' => $c->payableMonthly()] : null, BillingCycle::cases()))),
            'regions' => array_values($regions->map(static fn (Region $r): array => ['id' => $r->id, 'code' => $r->code, 'name' => $r->name, 'location' => $r->location, 'country_code' => $r->country_code,
                // Shown instead of the country's flag when the tenant set one.
                'icon_url' => $r->icon_path === null ? null : Storage::disk('public')->url($r->icon_path)])->all()),
            'images' => array_values($grouped),
            'sizes' => $sizeList,
            'network_offerings' => array_values(array_filter(array_map(static function (NetworkOffering $o) use ($at, $paidMonthly, $offeredRegions): ?array {
                $prices = $at($o->id, BillingCycle::cases());
                // The regions where the type has a network offering (docs/ADMIN_PLAN.md S3e).
                $regionIds = array_values(array_intersect(ProductOffering::query()->where('product_type', ProductOffering::NETWORK_TYPE)->where('product_id', $o->id)->pluck('region_id')->all(), $offeredRegions));

                // A shared network is free to join, and a free type free to make; any other type needs a price.
                return (! $o->isFree() && array_filter($prices) === []) || $regionIds === [] ? null : ['id' => $o->id, 'code' => $o->code, 'name' => $o->name, 'description' => $o->description, 'free' => $o->isFree(),
                    'kind' => $o->kind, 'services' => $o->services, 'egress_default_allow' => $o->egress_default_allow, 'prices' => $prices, 'paid_monthly' => $paidMonthly($o->offeringCode(), $prices), 'region_ids' => $regionIds];
            }, $networkOfferings->all()))),
            // Disks (boot disks of sizes without one, and volumes): price per GB for each cycle, and the bounds.
            'disk' => ($storage = $extras->where('kind', Extra::VOLUME)->sortBy('sort')->first()) === null ? null : ['name' => $storage->name, 'prices' => $option($storage),
                'paid_monthly' => $paidMonthly($storage->offeringCode(), $option($storage)),
                'min_boot_gb' => config()->integer('platform.compute.min_boot_disk_gb'), 'min_gb' => 10, 'max_gb' => 2000,
                'max_volumes_with_machine' => config()->integer('platform.compute.max_volumes_with_machine')],
            // Storage classes for volumes (docs/ADMIN_PLAN.md S3b): per GB, in the regions with a disk offering for them.
            'storage_classes' => array_values(array_filter($extras->where('kind', Extra::VOLUME)->sortBy('sort')->map(function (Extra $c) use ($option, $paidMonthly, $offeredRegions, $profile): ?array {
                $regionIds = array_values(array_intersect(ProductOffering::query()->where('product_type', ProductOffering::STORAGE_CLASS)->where('product_id', $c->id)->pluck('region_id')->all(), $offeredRegions));
                $prices = $option($c);

                // Unpriced on a set-up account: not sold; before billing is set up, shown without prices.
                return $regionIds === [] || ($profile?->isSetUp() === true && array_filter($prices) === []) ? null
                    : ['id' => $c->id, 'code' => $c->code, 'name' => $c->name, 'description' => $c->description, 'prices' => $prices, 'paid_monthly' => $paidMonthly($c->offeringCode(), $prices), 'region_ids' => $regionIds,
                        // Its plans (fixed sizes), each in the regions with a fixed-size offering for it; priced as the class per GB.
                        'plans' => array_values(VolumePlan::query()->where('storage_class_id', $c->id)->where('is_enabled', true)->orderBy('sort')->orderBy('size_gb')->get()
                            ->map(fn (VolumePlan $p): array => ['id' => $p->id, 'name' => $p->name, 'size_gb' => $p->size_gb,
                                'region_ids' => array_values(array_intersect(ProductOffering::query()->where('product_type', ProductOffering::VOLUME_PLAN)->where('product_id', $p->id)->pluck('region_id')->all(), $regionIds))])
                            ->filter(fn (array $p): bool => $p['region_ids'] !== [])->all())];
            })->all())),
            // Machine add-ons (docs/ADDONS.md): price per unit (machine, vCPU or GB of boot disk) for each machine cycle.
            'addons' => array_values($extras->where('kind', Extra::ADDON)->sortBy([['sort', 'asc'], ['name', 'asc']])->map(static fn (Extra $e): array => [
                'code' => $e->code, 'name' => $e->name, 'description' => $e->description, 'details' => $e->details, 'per' => $e->quantity_basis,
                'delivery' => $e->delivery, 'os_family' => $e->os_family, 'prices' => $option($e),
            ])->filter(static fn (array $e): bool => array_filter($e['prices']) !== [])->all()),
            // Account services (docs/ADDONS.md §2): their own price for each recurring cycle (monthly, yearly, …).
            'services' => array_values($extras->where('kind', Extra::SERVICE)->sortBy([['sort', 'asc'], ['name', 'asc']])->map(static fn (Extra $e): array => [
                'code' => $e->code, 'name' => $e->name, 'description' => $e->description, 'details' => $e->details, 'group' => $e->service_group, 'delivery' => $e->delivery,
                'prices' => array_filter($option($e), static fn (?array $p, string $c): bool => $c !== BillingCycle::HOURLY && $p !== null && $p['unit'] === BillingCycle::from($c)->unit(), ARRAY_FILTER_USE_BOTH),
            ])->filter(static fn (array $e): bool => $e['prices'] !== [])->all()),
            // One-time services (docs/ADDONS.md §3): the price of one (an hour, a machine migrated…).
            'one_time' => array_values($extras->where('kind', Extra::ONE_TIME)->sortBy([['sort', 'asc'], ['name', 'asc']])
                ->filter(static fn (Extra $e): bool => isset($priced["{$e->id}:once"]))->map(static fn (Extra $e): array => [
                    'code' => $e->code, 'name' => $e->name, 'description' => $e->description, 'details' => $e->details,
                    'price' => $priced["{$e->id}:once"] + ['excludes_tax' => true],
                ])->all()),
            'extras' => array_values($extras->where('kind', 'public_ipv4')->map(static fn (Extra $e): array => [
                'code' => $e->code, 'name' => $e->name, 'description' => $e->description, 'per' => $e->quantity_basis, 'prices' => $option($e),
            ])->filter(static fn (array $e): bool => array_filter($e['prices']) !== [])->all()),
        ];
    }

    /** @param  array<string, PriceReference>  $references */
    private function add(array &$references, string $key, ?PriceReference $reference): void
    {
        if ($reference !== null) {
            $references[$key] = $reference;
        }
    }
}
