<?php

declare(strict_types=1);

namespace Modules\Compute\Domain;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A time an alert fired, until it resolved.
 *
 * @property string $id
 * @property string $rule_id
 * @property string $machine_id
 * @property CarbonImmutable $started_at
 * @property CarbonImmutable|null $resolved_at
 * @property string $peak
 * @property 'recovered'|'machine_stopped'|'rule_changed'|null $resolution
 * @property-read MachineAlertRule $rule
 */
final class MachineAlertIncident extends Model
{
    use HasUuids;

    public $timestamps = false;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['started_at' => 'immutable_datetime', 'resolved_at' => 'immutable_datetime'];
    }

    /** @return BelongsTo<MachineAlertRule, $this> */
    public function rule(): BelongsTo
    {
        return $this->belongsTo(MachineAlertRule::class, 'rule_id');
    }
}
