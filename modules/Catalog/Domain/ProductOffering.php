<?php

declare(strict_types=1);

namespace Modules\Catalog\Domain;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * What a product the customer picks uses in one region's cloud (docs/ADMIN_PLAN.md S3a): a plan's compute offering,
 * later a storage class's disk offering, an image's template, a backup plan's backup offering.
 *
 * @property string $id
 * @property 'plan'|'storage_class'|'volume_plan'|'image'|'backup_plan'|'network_type' $product_type
 * @property string $product_id
 * @property string $region_id
 * @property string $offering_id the offering's ID in the cloud
 * @property array{custom?: bool, name?: string} $details custom: CPU and memory are sent with the machine
 */
final class ProductOffering extends Model
{
    use HasUuids;

    public const string PLAN = 'plan';

    public const string STORAGE_CLASS = 'storage_class';

    public const string VOLUME_PLAN = 'volume_plan';

    public const string IMAGE = 'image';

    public const string BACKUP_PLAN = 'backup_plan';

    public const string NETWORK_TYPE = 'network_type';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['details' => 'array'];
    }

    public static function for(string $type, string $productId, string $regionId): ?self
    {
        return self::query()->where('product_type', $type)->where('product_id', $productId)->where('region_id', $regionId)->first();
    }

    public function isCustom(): bool
    {
        return ($this->details['custom'] ?? false) === true;
    }
}
