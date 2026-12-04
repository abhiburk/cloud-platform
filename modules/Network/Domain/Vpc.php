<?php

declare(strict_types=1);

namespace Modules\Network\Domain;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Modules\Catalog\Domain\NetworkOffering;
use Modules\Catalog\Domain\Region;
use Modules\Organizations\Domain\Project;

/**
 * A customer's VPC (docs/NETWORKING.md, VPCs): of a VPC type, in one region, billed from when its router runs; its
 * tiers are networks with its id.
 *
 * @property string|null $description
 * @property CarbonImmutable|null $missing_since when the cloud was first seen without it (platform:cloud:reconcile)
 * @property string|null $provider_project the cloud project it was made in (null: the account itself)
 * @property string|null $provider_account the cloud account that owns it (null: made before per-organization accounts)
 * @property string $id
 * @property string $organization_id
 * @property string $project_id
 * @property-read Project $project
 * @property string $name
 * @property string $region_id
 * @property-read Region $region
 * @property string $type_id
 * @property-read NetworkOffering $type
 * @property string $cidr
 * @property string $billing_cycle
 * @property bool $paid_monthly
 * @property array{offering: string, charge_type: string, meter: string|null, billing_cycle: string|null, unit: string, quantity?: string} $price_reference
 * @property VpcStatus $status
 * @property string|null $pending_operation
 * @property string $provider_vpc_id
 * @property string|null $provider_job_id
 * @property string|null $source_nat_ip
 * @property string|null $failure_message
 * @property string|null $created_by
 * @property CarbonImmutable|null $ready_at
 * @property CarbonImmutable|null $billed_at
 * @property CarbonImmutable|null $removed_at
 * @property CarbonImmutable|null $billing_ended_at
 * @property CarbonImmutable $created_at
 */
final class Vpc extends Model
{
    use HasUuids;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['missing_since' => 'immutable_datetime', 'status' => VpcStatus::class, 'price_reference' => 'array', 'paid_monthly' => 'boolean', 'ready_at' => 'immutable_datetime', 'billed_at' => 'immutable_datetime',
            'removed_at' => 'immutable_datetime', 'billing_ended_at' => 'immutable_datetime', 'created_at' => 'immutable_datetime'];
    }

    /** @return BelongsTo<Region, $this> */
    public function region(): BelongsTo
    {
        return $this->belongsTo(Region::class);
    }

    /** @return BelongsTo<NetworkOffering, $this> */
    public function type(): BelongsTo
    {
        return $this->belongsTo(NetworkOffering::class, 'type_id');
    }

    /** @return BelongsTo<Project, $this> */
    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class)->withTrashed();   // history keeps a deleted project
    }

    /** @return HasMany<Network, $this> its tiers */
    public function tiers(): HasMany
    {
        return $this->hasMany(Network::class)->where('status', '!=', 'deleted')->orderBy('created_at');
    }
}
