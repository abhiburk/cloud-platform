<?php

declare(strict_types=1);

namespace Modules\Catalog\Domain;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A fixed size of a storage class ("SSD 50 GB"), made with a fixed-size disk offering in each region; priced as its
 * class per GB. Customers pick a plan or a custom size (the class's custom-size offering).
 *
 * @property string $id
 * @property string $storage_class_id
 * @property-read Extra $storageClass
 * @property string $name
 * @property int $size_gb
 * @property int $sort
 * @property bool $is_enabled
 */
final class VolumePlan extends Model
{
    use HasUuids;

    protected $table = 'catalog_volume_plans';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['size_gb' => 'integer', 'sort' => 'integer', 'is_enabled' => 'boolean'];
    }

    /** @return BelongsTo<Extra, $this> */
    public function storageClass(): BelongsTo
    {
        return $this->belongsTo(Extra::class, 'storage_class_id');
    }

    public function offeringIn(string $regionId): ?ProductOffering
    {
        return ProductOffering::for(ProductOffering::VOLUME_PLAN, $this->id, $regionId);
    }

    /** An offered plan with a disk offering in the region. */
    public static function offered(string $id, string $regionId): ?self
    {
        return self::query()->where('is_enabled', true)->whereKey($id)
            ->whereIn('id', ProductOffering::query()->where('product_type', ProductOffering::VOLUME_PLAN)->where('region_id', $regionId)->select('product_id'))->first();
    }
}
