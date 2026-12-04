<?php

declare(strict_types=1);

namespace Modules\Network\Domain;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * A machine behind a load balancer.
 *
 * @property string $id
 * @property string $load_balancer_id
 * @property string $machine_id
 * @property 'waiting'|'adding'|'active'|'removing'|'removed'|'failed' $status
 * @property string|null $provider_job_id
 * @property string|null $failure_message
 */
final class LoadBalancerMember extends Model
{
    use HasUuids;

    protected $guarded = ['id'];
}
