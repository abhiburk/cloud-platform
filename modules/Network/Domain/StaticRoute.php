<?php

declare(strict_types=1);

namespace Modules\Network\Domain;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Traffic for a range sent through a VPC's private gateway.
 *
 * @property string $id
 * @property string $organization_id
 * @property string $private_gateway_id
 * @property-read PrivateGateway $privateGateway
 * @property string $cidr
 * @property 'adding'|'active'|'deleting'|'deleted'|'failed' $status
 * @property string|null $provider_route_id
 * @property string|null $provider_job_id
 * @property string|null $failure_message
 * @property CarbonImmutable $created_at
 */
final class StaticRoute extends Model
{
    use HasUuids;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['created_at' => 'immutable_datetime', 'updated_at' => 'immutable_datetime'];
    }

    /** @return BelongsTo<PrivateGateway, $this> */
    public function privateGateway(): BelongsTo
    {
        return $this->belongsTo(PrivateGateway::class);
    }
}
