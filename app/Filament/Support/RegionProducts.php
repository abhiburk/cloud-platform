<?php

declare(strict_types=1);

namespace App\Filament\Support;

use App\Filament\Resources\Catalog\BackupPlanResource;
use App\Filament\Resources\Catalog\ImageResource;
use App\Filament\Resources\Catalog\NetworkOfferingResource;
use App\Filament\Resources\Catalog\SizeResource;
use App\Filament\Resources\Catalog\StorageClassResource;
use App\Filament\Resources\Catalog\VolumePlanResource;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Grouping\Group;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Modules\Catalog\Domain\Extra;
use Modules\Catalog\Domain\Image;
use Modules\Catalog\Domain\NetworkOffering;
use Modules\Catalog\Domain\ProductOffering;
use Modules\Catalog\Domain\Region;
use Modules\Catalog\Domain\Size;
use Modules\Catalog\Domain\VolumePlan;
use Modules\Infrastructure\Application\Connections;
use Modules\Infrastructure\Contracts\InventoryKind;
use Throwable;

/**
 * What a region sells (the region page's "Sold in this region"): every product with a cloud offering here, by kind,
 * whether customers see it (offered and priced) and the offering it uses; and what kinds the region lacks.
 */
final class RegionProducts
{
    public const array KINDS = [ProductOffering::PLAN => 'Compute plans', ProductOffering::IMAGE => 'OS versions', ProductOffering::STORAGE_CLASS => 'Storage classes', ProductOffering::VOLUME_PLAN => 'Volume plans',
        ProductOffering::NETWORK_TYPE => 'Network types', ProductOffering::BACKUP_PLAN => 'Backup plans'];

    /** @return array{query: \Closure(): Builder<ProductOffering>, columns: list<TextColumn>, sort: string, empty: string, group: Group, url: \Closure(ProductOffering): string} a RelatedTables spec */
    public static function table(string $regionId): array
    {
        return [
            'query' => fn (): Builder => ProductOffering::query()->where('region_id', $regionId)->whereIn('product_type', array_keys(self::KINDS))
                ->whereNotIn('product_id', Image::query()->whereNotNull('organization_id')->select('id')),   // customers' own templates aren't sold
            'sort' => 'product_type', 'empty' => 'Nothing is sold here yet: open a product and choose its offering in this region.',
            'group' => Group::make('product_type')->label('')->getTitleFromRecordUsing(fn (ProductOffering $p): string => self::KINDS[$p->product_type]),
            'url' => fn (ProductOffering $p): string => self::url($p),
            'columns' => [
                TextColumn::make('product')->label('Product')->weight('semibold')->state(fn (ProductOffering $p): string => (string) (self::product($p)?->getAttribute('name') ?? 'Removed'))
                    ->description(fn (ProductOffering $p): ?string => $p->product_type === ProductOffering::IMAGE ? null : self::product($p)?->getAttribute('code')),
                TextColumn::make('offering')->label('Cloud offering')->state(fn (ProductOffering $p): string => self::offeringName($p)),
                TextColumn::make('status')->label('For customers')->badge()->state(fn (ProductOffering $p): string => self::status($p))
                    ->color(fn (string $state): string => match ($state) {
                        'Sold' => 'success', 'No price' => 'warning', default => 'gray'
                    }),
            ],
        ];
    }

    /**
     * The kinds this region sells nothing of (an offered product with an offering here).
     *
     * @return list<string>
     */
    public static function gaps(string $regionId): array
    {
        $here = ProductOffering::query()->where('region_id', $regionId)->get();
        $missing = [];
        foreach ([ProductOffering::PLAN, ProductOffering::IMAGE, ProductOffering::STORAGE_CLASS, ProductOffering::NETWORK_TYPE] as $kind) {
            if (! $here->where('product_type', $kind)->contains(fn (ProductOffering $p): bool => self::status($p) === 'Sold')) {
                $missing[] = self::KINDS[$kind];
            }
        }

        return $missing;
    }

    /** The offering's name as mapped, else as the region's cloud lists it (older mappings kept only the ID). */
    private static function offeringName(ProductOffering $p): string
    {
        if (isset($p->details['name'])) {
            return $p->details['name'];
        }
        $kind = ['plan' => InventoryKind::ComputeOfferings, 'image' => InventoryKind::Templates, 'storage_class' => InventoryKind::DiskOfferings, 'volume_plan' => InventoryKind::DiskOfferings,
            'network_type' => InventoryKind::NetworkOfferings, 'backup_plan' => InventoryKind::BackupOfferings][$p->product_type];
        try {
            $connection = Region::query()->with('connection.provider')->find($p->region_id)?->connection;
            $item = $connection === null ? null : collect(app(Connections::class)->inventory($connection, $kind))->firstWhere('id', $p->offering_id);
        } catch (Throwable) {
            $item = null;
        }

        return $item->name ?? $p->offering_id;
    }

    private static function status(ProductOffering $p): string
    {
        $product = self::product($p);
        if ($product === null || ! $product->getAttribute('is_enabled')) {
            return 'Hidden';
        }
        if ($product instanceof VolumePlan) {
            $product = Extra::query()->find($product->storage_class_id);
            if ($product === null || ! $product->is_enabled) {
                return 'Hidden';
            }
        }
        $priced = $p->product_type === ProductOffering::IMAGE || ($product instanceof NetworkOffering && $product->kind === NetworkOffering::SHARED) || $product->getAttribute('cloudbill_offering') !== null || $product->getAttribute('term_offering') !== null;

        return $priced ? 'Sold' : 'No price';
    }

    private static function product(ProductOffering $p): ?Model
    {
        return match ($p->product_type) {
            ProductOffering::PLAN => Size::query()->find($p->product_id),
            ProductOffering::IMAGE => Image::query()->find($p->product_id),
            ProductOffering::NETWORK_TYPE => NetworkOffering::query()->find($p->product_id),
            ProductOffering::VOLUME_PLAN => VolumePlan::query()->find($p->product_id),
            default => Extra::query()->find($p->product_id),
        };
    }

    private static function url(ProductOffering $p): string
    {
        return match ($p->product_type) {
            ProductOffering::PLAN => SizeResource::getUrl('view', ['record' => $p->product_id]),
            ProductOffering::IMAGE => ImageResource::getUrl('view', ['record' => $p->product_id]),
            ProductOffering::STORAGE_CLASS => StorageClassResource::getUrl('view', ['record' => $p->product_id]),
            ProductOffering::BACKUP_PLAN => BackupPlanResource::getUrl('view', ['record' => $p->product_id]),
            ProductOffering::VOLUME_PLAN => VolumePlanResource::getUrl('view', ['record' => $p->product_id]),
            default => NetworkOfferingResource::getUrl('view', ['record' => $p->product_id]),
        };
    }
}
