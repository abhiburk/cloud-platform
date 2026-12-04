<?php

declare(strict_types=1);

namespace Modules\Network\Domain;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Catalog\Domain\NetworkOffering;
use Modules\Catalog\Domain\Region;
use Modules\Organizations\Domain\Project;

/**
 * An organization's isolated guest network, and where it stands with the provider and with CloudBill.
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
 * @property string $offering_id
 * @property string $cidr
 * @property string $gateway
 * @property string $billing_cycle
 * @property bool $paid_monthly
 * @property int $billing_version
 * @property string|null $billing_switch_to
 * @property bool $billing_switch_paid_monthly
 * @property CarbonImmutable|null $billing_switch_at
 * @property string|null $vpc_id the VPC it is a tier of
 * @property string|null $provider_acl_list_id the ACL list the tier uses in the cloud (null: default_allow)
 * @property string|null $acl_list_id the VPC's ACL list the tier uses (null: a built-in default)
 * @property 'deny'|null $acl_default with no list: allow all (null) or deny all
 * @property 'waiting'|'replacing'|null $acl_state waiting for its list to be ready; switching to it; null: in use
 * @property string|null $acl_job_id
 * @property 'isolated'|'l2'|'vpc_tier'|'shared' $kind
 * @property string|null $cidr null for an L2 network
 * @property string|null $gateway
 * @property array{offering: string, charge_type: string, meter: string|null, billing_cycle: string|null, unit: string, quantity?: string}|null $price_reference
 * @property NetworkStatus $status
 * @property string|null $pending_operation
 * @property string $provider_network_id
 * @property string|null $provider_job_id
 * @property string|null $source_nat_ip
 * @property string|null $failure_message
 * @property string|null $created_by
 * @property CarbonImmutable|null $implemented_at
 * @property CarbonImmutable|null $billed_at
 * @property CarbonImmutable|null $removed_at
 * @property CarbonImmutable|null $billing_ended_at
 * @property CarbonImmutable $created_at
 * @property-read Region $region
 * @property-read NetworkOffering $offering
 */
class Network extends Model
{
    use HasUuids;

    protected $guarded = ['id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['missing_since' => 'immutable_datetime', 'paid_monthly' => 'boolean', 'billing_switch_paid_monthly' => 'boolean', 'billing_switch_at' => 'immutable_datetime', 'billing_version' => 'integer', 'status' => NetworkStatus::class, 'price_reference' => 'array', 'implemented_at' => 'immutable_datetime', 'billed_at' => 'immutable_datetime',
            'removed_at' => 'immutable_datetime', 'billing_ended_at' => 'immutable_datetime', 'created_at' => 'immutable_datetime', 'updated_at' => 'immutable_datetime'];
    }

    /** @return BelongsTo<Region, $this> */
    public function region(): BelongsTo
    {
        return $this->belongsTo(Region::class);
    }

    /** @return BelongsTo<NetworkOffering, $this> */
    public function offering(): BelongsTo
    {
        return $this->belongsTo(NetworkOffering::class, 'offering_id');
    }

    /** @return BelongsTo<Project, $this> */
    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class)->withTrashed();   // history keeps a deleted project
    }

    /** @return BelongsTo<Vpc, $this> the VPC it is a tier of */
    public function vpc(): BelongsTo
    {
        return $this->belongsTo(Vpc::class);
    }

    /** Ordered, and not made in the cloud yet (Networks::provision). */
    public function isProvisioning(): bool
    {
        return in_array($this->pending_operation, ['create', 'creating'], true);
    }
}
