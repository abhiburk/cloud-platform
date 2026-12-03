<?php

declare(strict_types=1);

namespace Modules\Network\Domain;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Inbound traffic a public IP lets through (everything else is refused): TCP/UDP ports or ICMP, from some ranges.
 *
 * @property string $id
 * @property string $organization_id
 * @property string $public_ip_id
 * @property-read PublicIp $publicIp
 * @property 'tcp'|'udp'|'icmp' $protocol
 * @property int|null $start_port
 * @property int|null $end_port
 * @property list<string> $cidrs
 * @property 'adding'|'active'|'deleting'|'deleted'|'failed' $status
 * @property string|null $provider_rule_id
 * @property string|null $provider_job_id
 * @property string|null $failure_message
 * @property string|null $created_by
 * @property CarbonImmutable $created_at
 */
final class FirewallRule extends Model
{
    use HasUuids;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['cidrs' => 'array', 'start_port' => 'integer', 'end_port' => 'integer', 'created_at' => 'immutable_datetime', 'updated_at' => 'immutable_datetime'];
    }

    /** @return BelongsTo<PublicIp, $this> */
    public function publicIp(): BelongsTo
    {
        return $this->belongsTo(PublicIp::class);
    }
}
