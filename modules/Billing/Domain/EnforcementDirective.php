<?php

declare(strict_types=1);

namespace Modules\Billing\Domain;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * One CloudBill enforcement request as the portal carries it out (its id is CloudBill's).
 *
 * @property string $id
 * @property string|null $organization_id
 * @property string $action restrict, lift_restriction, suspend, resume or terminate
 * @property string|null $reason
 * @property string $status received, acting, in_progress, completed, failed, rejected or awaiting_staff
 * @property string|null $message
 * @property CarbonImmutable $received_at
 * @property CarbonImmutable|null $acted_at
 * @property CarbonImmutable|null $completed_at
 * @property CarbonImmutable $updated_at
 */
final class EnforcementDirective extends Model
{
    public $incrementing = false;

    protected $keyType = 'string';

    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['received_at' => 'immutable_datetime', 'acted_at' => 'immutable_datetime', 'completed_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime', 'updated_at' => 'immutable_datetime'];
    }
}
