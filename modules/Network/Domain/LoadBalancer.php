<?php

declare(strict_types=1);

namespace Modules\Network\Domain;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One public port of an extra IP shared by machines of its network (docs/NETWORKING.md, N3).
 *
 * @property string $id
 * @property string $organization_id
 * @property string $public_ip_id
 * @property-read PublicIp $publicIp
 * @property string $name
 * @property 'roundrobin'|'leastconn'|'source' $algorithm
 * @property 'tcp'|'udp' $protocol
 * @property int $public_port
 * @property int $private_port
 * @property 'adding'|'active'|'deleting'|'deleted'|'failed' $status
 * @property string|null $provider_lb_id
 * @property string|null $provider_job_id
 * @property string|null $failure_message
 * @property string|null $created_by
 * @property array{offering: string, charge_type: string, meter: string|null, billing_cycle: string|null, unit: string, quantity?: string}|null $price_reference
 * @property CarbonImmutable|null $active_at
 * @property CarbonImmutable|null $removed_at
 * @property CarbonImmutable|null $billed_at
 * @property CarbonImmutable|null $billing_ended_at
 * @property array{method: string, params: array<string, string>}|null $stickiness
 * @property array{method: string, params: array<string, string>}|null $stickiness_wanted
 * @property string|null $provider_stickiness_id
 * @property string|null $stickiness_status
 * @property string|null $stickiness_job_id
 * @property string|null $stickiness_failure
 * @property-read Collection<int, LoadBalancerMember> $members
 * @property CarbonImmutable $created_at
 */
final class LoadBalancer extends Model
{
    use HasUuids;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['public_port' => 'integer', 'private_port' => 'integer', 'stickiness' => 'array', 'stickiness_wanted' => 'array', 'price_reference' => 'array', 'active_at' => 'immutable_datetime', 'removed_at' => 'immutable_datetime',
            'billed_at' => 'immutable_datetime', 'billing_ended_at' => 'immutable_datetime', 'created_at' => 'immutable_datetime', 'updated_at' => 'immutable_datetime'];
    }

    /** @return BelongsTo<PublicIp, $this> */
    public function publicIp(): BelongsTo
    {
        return $this->belongsTo(PublicIp::class);
    }

    /** @return HasMany<LoadBalancerMember, $this> */
    public function members(): HasMany
    {
        return $this->hasMany(LoadBalancerMember::class);
    }
}
