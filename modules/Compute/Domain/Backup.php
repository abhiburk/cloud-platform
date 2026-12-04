<?php

declare(strict_types=1);

namespace Modules\Compute\Domain;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A backup of a machine, billed per GB until deleted.
 *
 * @property CarbonImmutable $created_at
 * @property string $id
 * @property string $organization_id
 * @property string $machine_id
 * @property-read Machine $machine
 * @property string $provider_backup_id
 * @property int $size_gb
 * @property 'ready'|'restoring'|'deleting'|'deleted' $status
 * @property string|null $provider_job_id
 * @property string|null $restore_to_machine_id the machine a disk of it is being restored to (as a new volume)
 * @property string|null $failure_message
 * @property array{offering: string, charge_type: string, meter: string|null, billing_cycle: string|null, unit: string, quantity?: string} $price_reference
 * @property CarbonImmutable $taken_at
 * @property CarbonImmutable|null $billed_at
 * @property CarbonImmutable|null $removed_at
 * @property CarbonImmutable|null $billing_ended_at
 */
final class Backup extends Model
{
    use HasUuids;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['price_reference' => 'array', 'size_gb' => 'integer', 'taken_at' => 'immutable_datetime', 'billed_at' => 'immutable_datetime', 'removed_at' => 'immutable_datetime',
            'billing_ended_at' => 'immutable_datetime', 'created_at' => 'immutable_datetime', 'updated_at' => 'immutable_datetime'];
    }

    /** @return BelongsTo<Machine, $this> */
    public function machine(): BelongsTo
    {
        return $this->belongsTo(Machine::class);
    }
}
