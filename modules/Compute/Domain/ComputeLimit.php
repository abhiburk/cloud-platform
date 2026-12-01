<?php

declare(strict_types=1);

namespace Modules\Compute\Domain;

use Illuminate\Database\Eloquent\Model;

/**
 * An organization's own limits, set by staff; without a row the defaults in config('platform.compute') apply.
 *
 * @property string $organization_id
 * @property int $max_machines
 * @property int $max_vcpus
 * @property int|null $max_volume_gb
 * @property int|null $max_networks
 */
class ComputeLimit extends Model
{
    protected $primaryKey = 'organization_id';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $guarded = [];

    /** @return array{max_machines: int, max_vcpus: int, max_volume_gb: int, max_networks: int} */
    public static function for(string $organizationId): array
    {
        $own = self::query()->find($organizationId);

        return [
            'max_machines' => $own->max_machines ?? config()->integer('platform.compute.max_machines'),
            'max_vcpus' => $own->max_vcpus ?? config()->integer('platform.compute.max_vcpus'),
            'max_volume_gb' => $own->max_volume_gb ?? config()->integer('platform.compute.max_volume_gb'),
            'max_networks' => $own->max_networks ?? config()->integer('platform.compute.max_networks'),
        ];
    }
}
