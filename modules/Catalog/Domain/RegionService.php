<?php

declare(strict_types=1);

namespace Modules\Catalog\Domain;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * A service's choices in one region (docs/ADMIN_PLAN.md §3a): settings from that zone's inventory (allowed offerings,
 * the disk offering for volumes…) and, for standalone services only, another connection and place serving it.
 *
 * @property string $id
 * @property string $region_id
 * @property string $service_key
 * @property string|null $connection_id null: the region's own connection
 * @property string|null $provider_zone_id
 * @property array<string, mixed> $settings
 */
final class RegionService extends Model
{
    use HasUuids;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['settings' => 'array'];
    }
}
