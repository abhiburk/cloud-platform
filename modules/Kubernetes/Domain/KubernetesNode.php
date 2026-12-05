<?php

declare(strict_types=1);

namespace Modules\Kubernetes\Domain;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One VM of a cluster, as the cloud reports it: a control node, an etcd node or a worker.
 *
 * @property string $id
 * @property string $kubernetes_cluster_id
 * @property string $provider_vm_id
 * @property string $name
 * @property 'control'|'etcd'|'worker' $role
 * @property string $state
 * @property string|null $private_ip
 * @property CarbonImmutable $joined_at
 * @property CarbonImmutable|null $removed_at
 * @property array{offering: string, charge_type: string, meter: string|null, billing_cycle: string|null, unit: string, quantity?: string}|null $price_reference
 * @property CarbonImmutable|null $billed_at
 * @property CarbonImmutable|null $billing_ended_at
 */
final class KubernetesNode extends Model
{
    use HasUuids;

    protected $guarded = ['id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['joined_at' => 'immutable_datetime', 'removed_at' => 'immutable_datetime', 'price_reference' => 'array', 'billed_at' => 'immutable_datetime', 'billing_ended_at' => 'immutable_datetime'];
    }

    /** @return BelongsTo<KubernetesCluster, $this> */
    public function cluster(): BelongsTo
    {
        return $this->belongsTo(KubernetesCluster::class, 'kubernetes_cluster_id');
    }
}
