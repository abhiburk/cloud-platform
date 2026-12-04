<?php

declare(strict_types=1);

namespace Modules\Network\Domain;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A VPC's private gateway: the VPC's address on another network of the organization, with static routes through it.
 *
 * @property string $id
 * @property string $organization_id
 * @property string $vpc_id
 * @property-read Vpc $vpc
 * @property string $network_id
 * @property-read Network $network
 * @property string $ip_address
 * @property string $gateway
 * @property string $netmask
 * @property bool $source_nat
 * @property string|null $acl_list_id
 * @property 'creating'|'ready'|'deleting'|'deleted'|'failed' $status
 * @property string|null $provider_gateway_id
 * @property string|null $provider_job_id
 * @property string|null $failure_message
 * @property string|null $created_by
 * @property CarbonImmutable $created_at
 */
final class PrivateGateway extends Model
{
    use HasUuids;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['source_nat' => 'boolean', 'created_at' => 'immutable_datetime', 'updated_at' => 'immutable_datetime'];
    }

    /** @return BelongsTo<Vpc, $this> */
    public function vpc(): BelongsTo
    {
        return $this->belongsTo(Vpc::class);
    }

    /** @return BelongsTo<Network, $this> */
    public function network(): BelongsTo
    {
        return $this->belongsTo(Network::class);
    }

    /** @return HasMany<StaticRoute, $this> */
    public function routes(): HasMany
    {
        return $this->hasMany(StaticRoute::class);
    }
}
