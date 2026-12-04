<?php

declare(strict_types=1);

namespace Modules\Network\Domain;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A rule of a VPC's network ACL list (docs/NETWORKING.md, VPCs): applied in number order; what no rule allows is denied.
 *
 * @property string $id
 * @property string $organization_id
 * @property string|null $network_id the tier it was first written for (lists made before they were the VPC's)
 * @property string $acl_list_id
 * @property-read NetworkAclList $list
 * @property int $number
 * @property 'tcp'|'udp'|'icmp'|'all' $protocol
 * @property int|null $start_port
 * @property int|null $end_port
 * @property list<string> $cidrs
 * @property 'allow'|'deny' $action
 * @property 'ingress'|'egress' $direction
 * @property int|null $icmp_type
 * @property int|null $icmp_code
 * @property string|null $reason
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
        return ['cidrs' => 'array', 'number' => 'integer', 'start_port' => 'integer', 'end_port' => 'integer', 'icmp_type' => 'integer', 'icmp_code' => 'integer', 'created_at' => 'immutable_datetime', 'updated_at' => 'immutable_datetime'];
    }

    /** @return BelongsTo<NetworkAclList, $this> */
    public function list(): BelongsTo
    {
        return $this->belongsTo(NetworkAclList::class, 'acl_list_id');
    }
}
