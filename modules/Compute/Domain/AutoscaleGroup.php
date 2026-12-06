<?php

declare(strict_types=1);

namespace Modules\Compute\Domain;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Modules\Catalog\Domain\Image;
use Modules\Catalog\Domain\Region;
use Modules\Catalog\Domain\Size;
use Modules\Network\Domain\LoadBalancer;
use Modules\Network\Domain\Network;
use Modules\Network\Domain\PublicIp;

/**
 * An autoscale group (docs/MACHINE_AUTOSCALING.md): machines CloudStack adds and removes behind a load balancer.
 *
 * @property string $id
 * @property string $organization_id
 * @property string|null $project_id
 * @property string $region_id
 * @property string $network_id
 * @property string $public_ip_id
 * @property string|null $load_balancer_id
 * @property string $name
 * @property 'creating'|'active'|'paused'|'updating'|'deleting'|'deleted'|'failed' $status
 * @property string|null $pending_operation
 * @property string|null $provider_group_id
 * @property string|null $provider_account
 * @property string|null $provider_project
 * @property string $size_id
 * @property string $image_id
 * @property string|null $ssh_key_id
 * @property string|null $ssh_key_name
 * @property int|null $boot_disk_gb
 * @property int $min_members
 * @property int $max_members
 * @property list<array{action: string, name: string, duration_seconds: int, quiet_seconds: int, conditions: list<array{counter_id: string, counter_name: string, operator: string, threshold: int}>}>|null $policies
 * @property int $interval_seconds
 * @property int $expunge_grace_seconds
 * @property list<string>|null $ssh_key_ids
 * @property list<string>|null $affinity_group_ids
 * @property string|null $user_data
 * @property bool $owns_load_balancer
 * @property array{offering: string, charge_type: string, meter: string|null, billing_cycle: string|null, unit: string, quantity?: string}|null $price_reference
 * @property array{offering: string, charge_type: string, meter: string|null, billing_cycle: string|null, unit: string, quantity?: string}|null $disk_price_reference
 * @property string|null $failure_message
 * @property string|null $created_by
 * @property CarbonImmutable|null $ready_at
 * @property CarbonImmutable|null $deleted_at
 * @property CarbonImmutable|null $billed_at
 * @property CarbonImmutable|null $billing_ended_at
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 * @property-read Region $region
 * @property-read Network $network
 * @property-read PublicIp $publicIp
 * @property-read LoadBalancer|null $loadBalancer
 * @property-read Size $size
 * @property-read Image $image
 * @property-read int|null $members_count
 */
final class AutoscaleGroup extends Model
{
    use HasUuids;

    public const int MAX_MEMBERS = 10;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['min_members' => 'integer', 'max_members' => 'integer', 'boot_disk_gb' => 'integer', 'interval_seconds' => 'integer', 'expunge_grace_seconds' => 'integer',
            'policies' => 'array', 'ssh_key_ids' => 'array', 'affinity_group_ids' => 'array', 'owns_load_balancer' => 'boolean', 'price_reference' => 'array', 'disk_price_reference' => 'array',
            'ready_at' => 'immutable_datetime', 'deleted_at' => 'immutable_datetime', 'billed_at' => 'immutable_datetime', 'billing_ended_at' => 'immutable_datetime', 'created_at' => 'immutable_datetime', 'updated_at' => 'immutable_datetime'];
    }

    /** @return BelongsTo<Region, $this> */
    public function region(): BelongsTo
    {
        return $this->belongsTo(Region::class);
    }

    /** @return BelongsTo<Network, $this> */
    public function network(): BelongsTo
    {
        return $this->belongsTo(Network::class);
    }

    /** @return BelongsTo<PublicIp, $this> */
    public function publicIp(): BelongsTo
    {
        return $this->belongsTo(PublicIp::class);
    }

    /** @return BelongsTo<LoadBalancer, $this> */
    public function loadBalancer(): BelongsTo
    {
        return $this->belongsTo(LoadBalancer::class);
    }

    /** @return BelongsTo<Size, $this> */
    public function size(): BelongsTo
    {
        return $this->belongsTo(Size::class);
    }

    /** @return BelongsTo<Image, $this> */
    public function image(): BelongsTo
    {
        return $this->belongsTo(Image::class);
    }

    /** @return HasMany<AutoscaleMember, $this> the machines it has now */
    public function members(): HasMany
    {
        return $this->hasMany(AutoscaleMember::class)->whereNull('removed_at');
    }

    /** @return HasMany<AutoscaleMember, $this> every machine it had */
    public function allMembers(): HasMany
    {
        return $this->hasMany(AutoscaleMember::class);
    }
}
