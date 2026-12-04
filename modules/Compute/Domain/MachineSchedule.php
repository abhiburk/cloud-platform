<?php

declare(strict_types=1);

namespace Modules\Compute\Domain;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A machine schedule: an action when a cron expression matches in its time zone, between starts_at and ends_at.
 *
 * @property string $id
 * @property string $machine_id
 * @property-read Machine $machine
 * @property 'start'|'stop'|'force_stop'|'reboot' $action
 * @property string $cron
 * @property string $timezone
 * @property CarbonImmutable|null $starts_at
 * @property CarbonImmutable|null $ends_at
 * @property bool $enabled
 * @property string|null $description
 * @property CarbonImmutable|null $next_run_at
 * @property CarbonImmutable|null $last_run_at
 * @property string|null $last_result
 * @property string|null $provider_schedule_id
 * @property bool $held a start schedule switched off in the cloud while the account isn't ready for service
 * @property string|null $created_by
 * @property CarbonImmutable $created_at
 */
final class MachineSchedule extends Model
{
    use HasUuids;

    public const array ACTIONS = ['start' => 'Start', 'stop' => 'Stop', 'force_stop' => 'Force stop', 'reboot' => 'Reboot'];

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['enabled' => 'boolean', 'held' => 'boolean', 'starts_at' => 'immutable_datetime', 'ends_at' => 'immutable_datetime', 'next_run_at' => 'immutable_datetime',
            'last_run_at' => 'immutable_datetime', 'created_at' => 'immutable_datetime', 'updated_at' => 'immutable_datetime'];
    }

    /** @return BelongsTo<Machine, $this> */
    public function machine(): BelongsTo
    {
        return $this->belongsTo(Machine::class);
    }
}
