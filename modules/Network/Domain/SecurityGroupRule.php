<?php

declare(strict_types=1);

namespace Modules\Network\Domain;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One rule of a security group: traffic in (ingress) from a CIDR, or out (egress) to one, by protocol and ports.
 *
 * @property string $id
 * @property string $security_group_id
 * @property-read SecurityGroup $securityGroup
 * @property 'ingress'|'egress' $direction
 * @property 'tcp'|'udp'|'icmp'|'all' $protocol
 * @property int|null $start_port
 * @property int|null $end_port
 * @property string $cidr
 * @property 'adding'|'active'|'deleting'|'deleted'|'failed' $status
 * @property string|null $provider_rule_id
 * @property string|null $provider_job_id
 * @property string|null $failure_message
 * @property CarbonImmutable $created_at
 */
final class SecurityGroupRule extends Model
{
    use HasUuids;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['start_port' => 'integer', 'end_port' => 'integer', 'created_at' => 'immutable_datetime', 'updated_at' => 'immutable_datetime'];
    }

    /** @return BelongsTo<SecurityGroup, $this> */
    public function securityGroup(): BelongsTo
    {
        return $this->belongsTo(SecurityGroup::class);
    }
}
