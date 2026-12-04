<?php

declare(strict_types=1);

namespace Modules\Network\Domain;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * A VPN user of the organization in a region's cloud: signs in to all its remote access VPNs there. CloudStack keeps
 * the password; the portal never does.
 *
 * @property string $id
 * @property string $organization_id
 * @property string $region_id
 * @property string $username
 * @property 'adding'|'active'|'removing'|'removed'|'failed' $status
 * @property string|null $provider_job_id
 * @property string|null $failure_message
 * @property string|null $created_by
 * @property CarbonImmutable $created_at
 */
final class VpnUser extends Model
{
    use HasUuids;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['created_at' => 'immutable_datetime', 'updated_at' => 'immutable_datetime'];
    }
}
