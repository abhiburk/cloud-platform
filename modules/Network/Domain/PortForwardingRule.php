<?php

declare(strict_types=1);

namespace Modules\Network\Domain;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Public ports of an extra IP → the same number of ports on a machine of its network (docs/NETWORKING.md, N3).
 *
 * @property string $id
 * @property string $organization_id
 * @property string $public_ip_id
 * @property-read PublicIp $publicIp
 * @property string $machine_id
 * @property 'tcp'|'udp' $protocol
 * @property int $public_start
 * @property int $public_end
 * @property int $private_start
 * @property int $private_end
 * @property 'adding'|'active'|'deleting'|'deleted'|'failed' $status
 * @property string|null $provider_rule_id
 * @property string|null $provider_job_id
 * @property string|null $failure_message
 * @property string|null $created_by
 * @property CarbonImmutable $created_at
 */
final class PortForwardingRule extends Model
{
    use HasUuids;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['public_start' => 'integer', 'public_end' => 'integer', 'private_start' => 'integer', 'private_end' => 'integer', 'created_at' => 'immutable_datetime', 'updated_at' => 'immutable_datetime'];
    }

    /** @return BelongsTo<PublicIp, $this> */
    public function publicIp(): BelongsTo
    {
        return $this->belongsTo(PublicIp::class);
    }
}
