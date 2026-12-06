<?php

declare(strict_types=1);

namespace Modules\Compute\Domain;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A machine an autoscale group made, while it has it.
 *
 * @property string $id
 * @property string $autoscale_group_id
 * @property string $provider_vm_id
 * @property string $name
 * @property string $state
 * @property string|null $private_ip
 * @property CarbonImmutable $joined_at
 * @property CarbonImmutable|null $removed_at
 * @property CarbonImmutable|null $billed_at
 * @property CarbonImmutable|null $billing_ended_at
 * @property-read AutoscaleGroup $group
 */
final class AutoscaleMember extends Model
{
    use HasUuids;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['joined_at' => 'immutable_datetime', 'removed_at' => 'immutable_datetime', 'billed_at' => 'immutable_datetime', 'billing_ended_at' => 'immutable_datetime'];
    }

    /** @return BelongsTo<AutoscaleGroup, $this> */
    public function group(): BelongsTo
    {
        return $this->belongsTo(AutoscaleGroup::class, 'autoscale_group_id');
    }
}
