<?php

declare(strict_types=1);

namespace Modules\Network\Domain;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A VPC's site-to-site VPN gateway (one per VPC): its end of the tunnels, on the VPC's public address.
 *
 * @property string $id
 * @property string $organization_id
 * @property string $vpc_id
 * @property-read Vpc $vpc
 * @property 'creating'|'ready'|'deleting'|'deleted'|'failed' $status
 * @property string|null $public_ip
 * @property string|null $provider_gateway_id
 * @property string|null $provider_job_id
 * @property string|null $failure_message
 * @property CarbonImmutable $created_at
 */
final class VpnGateway extends Model
{
    use HasUuids;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['created_at' => 'immutable_datetime', 'updated_at' => 'immutable_datetime'];
    }

    /** @return BelongsTo<Vpc, $this> */
    public function vpc(): BelongsTo
    {
        return $this->belongsTo(Vpc::class);
    }
}
