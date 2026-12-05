<?php

declare(strict_types=1);

namespace Modules\Kubernetes\Domain;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Modules\Catalog\Domain\Region;
use Modules\Catalog\Domain\Size;
use Modules\Organizations\Domain\Organization;

/**
 * A customer's Kubernetes cluster (docs/KUBERNETES.md): CloudStack Kubernetes Service, CloudManaged.
 *
 * @property string $id
 * @property string $organization_id
 * @property string|null $project_id
 * @property string $region_id
 * @property string $name
 * @property ClusterStatus $status
 * @property string|null $pending_operation
 * @property string|null $provider_cluster_id
 * @property string|null $provider_job_id
 * @property string|null $provider_account
 * @property string|null $provider_project
 * @property string $kubernetes_version_id
 * @property string $size_id
 * @property int $workers
 * @property int $control_nodes
 * @property bool $autoscaling
 * @property int|null $min_workers
 * @property int|null $max_workers
 * @property string|null $ssh_key_id
 * @property string|null $ssh_key_name
 * @property int|null $node_disk_gb
 * @property string|null $provider_network_id
 * @property string|null $provider_public_ip_id
 * @property string|null $public_ip
 * @property string|null $endpoint
 * @property string|null $failure_message
 * @property string|null $created_by
 * @property array{offering: string, charge_type: string, meter: string|null, billing_cycle: string|null, unit: string, quantity?: string}|null $price_reference
 * @property array{offering: string, charge_type: string, meter: string|null, billing_cycle: string|null, unit: string, quantity?: string}|null $node_price_reference
 * @property array{offering: string, charge_type: string, meter: string|null, billing_cycle: string|null, unit: string, quantity?: string}|null $disk_price_reference
 * @property array{offering: string, charge_type: string, meter: string|null, billing_cycle: string|null, unit: string, quantity?: string}|null $ip_price_reference
 * @property CarbonImmutable|null $billed_at
 * @property CarbonImmutable|null $billing_ended_at
 * @property CarbonImmutable|null $ready_at
 * @property CarbonImmutable|null $deleted_at
 * @property CarbonImmutable $created_at
 * @property-read Region $region
 * @property-read Size $size
 * @property-read KubernetesVersion $version
 */
final class KubernetesCluster extends Model
{
    use HasUuids;

    protected $guarded = ['id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['status' => ClusterStatus::class, 'autoscaling' => 'boolean', 'ready_at' => 'immutable_datetime', 'deleted_at' => 'immutable_datetime', 'created_at' => 'immutable_datetime',
            'workers' => 'integer', 'control_nodes' => 'integer', 'min_workers' => 'integer', 'max_workers' => 'integer', 'node_disk_gb' => 'integer',
            'price_reference' => 'array', 'node_price_reference' => 'array', 'disk_price_reference' => 'array', 'ip_price_reference' => 'array',
            'billed_at' => 'immutable_datetime', 'billing_ended_at' => 'immutable_datetime'];
    }

    /** @return BelongsTo<Organization, $this> */
    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    /** @return BelongsTo<Region, $this> */
    public function region(): BelongsTo
    {
        return $this->belongsTo(Region::class);
    }

    /** @return BelongsTo<Size, $this> */
    public function size(): BelongsTo
    {
        return $this->belongsTo(Size::class);
    }

    /** @return BelongsTo<KubernetesVersion, $this> */
    public function version(): BelongsTo
    {
        return $this->belongsTo(KubernetesVersion::class, 'kubernetes_version_id');
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** @return HasMany<KubernetesNode, $this> the nodes now (removed ones are kept for history and billing) */
    public function nodes(): HasMany
    {
        return $this->hasMany(KubernetesNode::class)->whereNull('removed_at');
    }

    /** @return HasMany<KubernetesNode, $this> every node it had, removed ones too */
    public function allNodes(): HasMany
    {
        return $this->hasMany(KubernetesNode::class);
    }

    /** @return HasMany<KubernetesClusterEvent, $this> */
    public function events(): HasMany
    {
        return $this->hasMany(KubernetesClusterEvent::class);
    }

    public function isHa(): bool
    {
        return $this->control_nodes > 1;
    }
}
