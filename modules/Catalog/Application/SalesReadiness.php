<?php

declare(strict_types=1);

namespace Modules\Catalog\Application;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Modules\Catalog\Domain\Extra;
use Modules\Catalog\Domain\Image;
use Modules\Catalog\Domain\NetworkOffering;
use Modules\Catalog\Domain\ProductOffering;
use Modules\Catalog\Domain\Region;
use Modules\Catalog\Domain\Size;
use Modules\Infrastructure\Application\Connections;
use Modules\Infrastructure\Contracts\InventoryKind;
use Modules\Infrastructure\Domain\Connection;
use Throwable;

/**
 * What stops the catalogue from selling (the admin dashboard's "Ready to sell"): products offered but in no region,
 * without a price, or whose cloud offering is gone; products ready but hidden; offered regions with nothing to sell;
 * connections that are down. Each check counts what is affected.
 */
final readonly class SalesReadiness
{
    /** product type => [label, plural, inventory kind] */
    private const array TYPES = [
        ProductOffering::PLAN => ['Compute plans', 'plans', InventoryKind::ComputeOfferings],
        ProductOffering::STORAGE_CLASS => ['Storage classes', 'storage classes', InventoryKind::DiskOfferings],
        ProductOffering::BACKUP_PLAN => ['Backup plans', 'backup plans', InventoryKind::BackupOfferings],
        ProductOffering::NETWORK_TYPE => ['Network types', 'network types', InventoryKind::NetworkOfferings],
        ProductOffering::IMAGE => ['OS versions', 'OS versions', InventoryKind::Templates],
    ];

    public function __construct(private Connections $connections) {}

    /**
     * @return list<array{key: string, type: string|null, label: string, hint: string, count: int, tone: 'danger'|'warning'|'info'}>
     */
    public function issues(): array
    {
        $issues = [];
        $mapped = ProductOffering::query()->get()->groupBy('product_type')->all();
        foreach (self::TYPES as $type => [$label, $plural]) {
            $products = $this->products($type);
            $inRegions = ($mapped[$type] ?? collect())->pluck('product_id')->unique();
            $priced = fn (Model $p): bool => $type === ProductOffering::IMAGE || ($p instanceof NetworkOffering && $p->kind === NetworkOffering::SHARED) || $p->getAttribute('cloudbill_offering') !== null || $p->getAttribute('term_offering') !== null;

            $issues[] = ['key' => "{$type}.no_region", 'type' => $type, 'label' => "{$label}: offered in no region", 'tone' => 'danger',
                'hint' => "Offered, but no region has a cloud offering for them: customers can't see them.",
                'count' => $products->filter(fn (Model $p): bool => (bool) $p->getAttribute('is_enabled') && ! $inRegions->contains($p->getKey()))->count()];
            if ($type !== ProductOffering::IMAGE) {
                $issues[] = ['key' => "{$type}.no_price", 'type' => $type, 'label' => "{$label}: no CloudBill price", 'tone' => 'warning',
                    'hint' => "Available in a region but without a price, so they can't be offered.",
                    'count' => $products->filter(fn (Model $p): bool => $inRegions->contains($p->getKey()) && ! $priced($p))->count()];
            }
            $issues[] = ['key' => "{$type}.hidden_ready", 'type' => $type, 'label' => "{$label}: ready but hidden", 'tone' => 'info',
                'hint' => 'Priced and available in a region; turn on "Offered" to sell them.',
                'count' => $products->filter(fn (Model $p): bool => ! $p->getAttribute('is_enabled') && $inRegions->contains($p->getKey()) && $priced($p))->count()];
        }
        foreach ($this->gone() as $type => $count) {
            $issues[] = ['key' => "{$type}.gone", 'type' => $type, 'label' => self::TYPES[$type][0].': offering gone from the cloud', 'tone' => 'danger',
                'hint' => 'Mapped to a cloud offering the region\'s cloud no longer has: deploys there fail.', 'count' => $count];
        }
        $issues[] = ['key' => 'regions.empty', 'type' => null, 'label' => 'Regions with nothing to sell', 'tone' => 'warning',
            'hint' => 'Offered regions without an offered plan or OS version available there.', 'count' => $this->emptyRegions($mapped)];
        $issues[] = ['key' => 'connections.down', 'type' => null, 'label' => 'Connections not connected', 'tone' => 'danger',
            'hint' => 'Their regions can\'t create anything until the connection works again.',
            'count' => Connection::query()->where('is_active', true)->where('status', '!=', 'connected')->count()];

        return array_values(array_filter($issues, static fn (array $i): bool => $i['count'] > 0));
    }

    /** @return Collection<int, Size>|Collection<int, Extra>|Collection<int, NetworkOffering>|Collection<int, Image> */
    private function products(string $type): Collection
    {
        return match ($type) {
            ProductOffering::PLAN => Size::query()->get(),
            ProductOffering::STORAGE_CLASS => Extra::query()->where('kind', Extra::VOLUME)->get(),
            ProductOffering::BACKUP_PLAN => Extra::query()->where('kind', Extra::BACKUP_PLAN)->get(),
            ProductOffering::NETWORK_TYPE => NetworkOffering::query()->get(),
            default => Image::query()->public()->get(),
        };
    }

    /**
     * Offered products' mappings whose offering the region's cloud no longer lists (cached inventory; a cloud that
     * can't be read is left out, it shows as a connection problem).
     *
     * @return list<array{type: string, kind: string, product: string, region: string, key: string}>
     */
    public function goneOfferings(): array
    {
        $regions = Region::query()->with('connection.provider')->get()->keyBy('id');
        $gone = [];
        foreach (self::TYPES as $type => [$label, , $kind]) {
            $offered = $this->products($type)->filter(fn (Model $p): bool => (bool) $p->getAttribute('is_enabled'))->keyBy(fn (Model $p): string => (string) $p->getKey());
            foreach (ProductOffering::query()->where('product_type', $type)->whereIn('product_id', $offered->keys())->get() as $m) {
                $region = $regions[$m->region_id] ?? null;
                $connection = $region?->connection;
                if ($region === null || $connection === null || $connection->status !== 'connected') {
                    continue;
                }
                try {
                    $ids = array_map(static fn ($i): string => $i->id, $this->connections->inventory($connection, $kind));
                } catch (Throwable) {
                    continue;
                }
                if (! in_array($m->offering_id, $ids, true)) {
                    $gone[] = ['type' => $type, 'kind' => $label, 'product' => (string) $offered->get($m->product_id)?->getAttribute('name'), 'region' => $region->name, 'key' => "{$type}:{$m->product_id}:{$m->region_id}"];
                }
            }
        }

        return $gone;
    }

    /** @return array<string, int> per product type */
    private function gone(): array
    {
        return array_count_values(array_column($this->goneOfferings(), 'type'));
    }

    /** @param  array<int|string, Collection<int, ProductOffering>>  $mapped */
    private function emptyRegions(array $mapped): int
    {
        $offeredPlans = Size::query()->where('is_enabled', true)->pluck('id');
        $offeredImages = Image::query()->public()->where('is_enabled', true)->pluck('id');
        $plans = ($mapped[ProductOffering::PLAN] ?? collect())->whereIn('product_id', $offeredPlans)->pluck('region_id')->unique();
        $images = ($mapped[ProductOffering::IMAGE] ?? collect())->whereIn('product_id', $offeredImages)->pluck('region_id')->unique();

        return Region::query()->offered()->get()->filter(fn (Region $r): bool => ! $plans->contains($r->id) || ! $images->contains($r->id))->count();
    }
}
