<?php

declare(strict_types=1);

namespace Modules\Organizations\Domain;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * A staff member signed into the portal as a customer, for support.
 *
 * @property string $id
 * @property string $staff_id
 * @property string $user_id
 * @property string $organization_id
 * @property string $reason
 * @property CarbonImmutable $started_at
 * @property CarbonImmutable|null $ended_at
 */
final class StaffImpersonation extends Model
{
    use HasUuids;

    public $timestamps = false;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['started_at' => 'immutable_datetime', 'ended_at' => 'immutable_datetime'];
    }
}
