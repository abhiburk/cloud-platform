<?php

declare(strict_types=1);

namespace Modules\Network\Domain;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A VPC tier's ACL rule (docs/NETWORKING.md, VPCs): applied in number order; what no rule allows is denied.
 *
 * @property string $id
 * @property string $organization_id
 * @property string $network_id
 * @property-read Network $network
 * @property int $number
 * @property 'tcp'|'udp'|'icmp'|'all' $protocol
 * @property int|null $start_port
 * @property int|null $end_port
 * @property list<string> $cidrs
 * @property 'allow'|'deny' $action
 * @property 'ingress'|'egress' $direction
 * @property 'waiting'|'adding'|'active'|'deleting'|'deleted'|'failed' $status
 * @property string|null $provider_rule_id
 * @property string|null $provider_job_id
 * @property string|null $failure_message
 * @property string|null $created_by
 * @property CarbonImmutable $created_at
 */
final class NetworkAclRule extends Model
{
    use HasUuids;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['cidrs' => 'array', 'number' => 'integer', 'start_port' => 'integer', 'end_port' => 'integer', 'created_at' => 'immutable_datetime', 'updated_at' => 'immutable_datetime'];
    }

    /** @return BelongsTo<Network, $this> */
    public function network(): BelongsTo
    {
        return $this->belongsTo(Network::class);
    }
}
