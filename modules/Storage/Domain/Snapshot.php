<?php

declare(strict_types=1);

namespace Modules\Storage\Domain;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Compute\Domain\Machine;

/**
 * A point-in-time copy of a volume, or of all a machine's disks (a CloudStack VM snapshot, disk-only), billed per GB-hour
 * while it exists. A volume snapshot outlives its volume (as in CloudStack); a machine snapshot goes with its machine.
 *
 * @property string $id
 * @property bool $with_memory a machine snapshot that kept its memory too
 * @property string $organization_id
 * @property string $project_id
 * @property string $kind volume | machine
 * @property string|null $schedule_id taken by a recurring schedule (SnapshotSchedule)
 * @property string|null $volume_id
 * @property-read Volume|null $volume
 * @property string|null $machine_id
 * @property-read Machine|null $machine
 * @property string $name
 * @property int $size_gb
 * @property string $status creating | ready | reverting | deleting | deleted | failed
 * @property string|null $pending_operation
 * @property string|null $provider_snapshot_id
 * @property string|null $provider_job_id
 * @property array{offering: string, charge_type: string, meter: string|null, billing_cycle: string|null, unit: string, quantity?: string} $price_reference
 * @property string|null $failure_message
 * @property string|null $created_by
 * @property CarbonImmutable|null $ready_at
 * @property CarbonImmutable|null $billed_at
 * @property CarbonImmutable|null $removed_at
 * @property CarbonImmutable|null $billing_ended_at
 * @property CarbonImmutable $created_at
 */
class Snapshot extends Model
{
    use HasUuids;

    protected $guarded = ['id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['with_memory' => 'boolean', 'size_gb' => 'integer', 'price_reference' => 'array', 'ready_at' => 'immutable_datetime', 'billed_at' => 'immutable_datetime',
            'removed_at' => 'immutable_datetime', 'billing_ended_at' => 'immutable_datetime', 'created_at' => 'immutable_datetime', 'updated_at' => 'immutable_datetime'];
    }

    /** @return BelongsTo<Machine, $this> */
    public function machine(): BelongsTo
    {
        return $this->belongsTo(Machine::class);
    }

    /** @return BelongsTo<Volume, $this> */
    public function volume(): BelongsTo
    {
        return $this->belongsTo(Volume::class);
    }
}
