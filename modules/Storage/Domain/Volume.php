<?php

declare(strict_types=1);

namespace Modules\Storage\Domain;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Catalog\Domain\Extra;
use Modules\Catalog\Domain\Region;
use Modules\Compute\Domain\Machine;
use Modules\Organizations\Domain\Project;

/**
 * A data volume an organization keeps, and where it stands with the provider and with CloudBill.
 *
 * @property CarbonImmutable|null $missing_since when the cloud was first seen without it (platform:cloud:reconcile)
 * @property string|null $provider_project the cloud project it was made in (null: the account itself)
 * @property string|null $provider_account the cloud account that owns it (null: the connection's own)
 * @property string $id
 * @property string $organization_id
 * @property string $project_id
 * @property-read Project $project
 * @property string $name
 * @property string $kind data | boot
 * @property int|null $billed_size_gb the size CloudBill was last told
 * @property string $region_id
 * @property string|null $storage_class_id
 * @property string|null $volume_plan_id a fixed size of its class (null: a custom size)
 * @property string|null $plan_change the plan it is moving to ('custom': off its plan)
 * @property int $size_gb
 * @property string $billing_cycle
 * @property bool $paid_monthly
 * @property int $billing_version
 * @property string|null $billing_switch_to
 * @property bool $billing_switch_paid_monthly
 * @property CarbonImmutable|null $billing_switch_at
 * @property array{offering: string, charge_type: string, meter: string|null, billing_cycle: string|null, unit: string, quantity?: string} $price_reference
 * @property VolumeStatus $status
 * @property string|null $pending_operation
 * @property string|null $provider_volume_id
 * @property string|null $provider_job_id
 * @property string|null $machine_id
 * @property string|null $attach_to_machine_id
 * @property int|null $device_id
 * @property string|null $failure_message
 * @property string|null $created_by
 * @property CarbonImmutable|null $ready_at
 * @property CarbonImmutable|null $billed_at
 * @property CarbonImmutable|null $removed_at
 * @property CarbonImmutable|null $billing_ended_at
 * @property CarbonImmutable $created_at
 * @property-read Region $region
 * @property-read Machine|null $machine
 */
class Volume extends Model
{
    use HasUuids;

    protected $guarded = ['id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['missing_since' => 'immutable_datetime', 'paid_monthly' => 'boolean', 'billing_switch_paid_monthly' => 'boolean', 'billing_switch_at' => 'immutable_datetime', 'billing_version' => 'integer', 'status' => VolumeStatus::class, 'price_reference' => 'array', 'size_gb' => 'integer', 'device_id' => 'integer',
            'ready_at' => 'immutable_datetime', 'billed_at' => 'immutable_datetime', 'removed_at' => 'immutable_datetime',
            'billing_ended_at' => 'immutable_datetime', 'created_at' => 'immutable_datetime', 'updated_at' => 'immutable_datetime'];
    }

    /** @return BelongsTo<Region, $this> */
    public function region(): BelongsTo
    {
        return $this->belongsTo(Region::class);
    }

    /** @return BelongsTo<Machine, $this> */
    public function machine(): BelongsTo
    {
        return $this->belongsTo(Machine::class);
    }

    /** The device name inside the machine (vdb for the first data disk). */
    public function device(): ?string
    {
        return $this->device_id === null ? null : '/dev/vd'.(range('a', 'z')[$this->device_id] ?? '?');
    }

    /** @return BelongsTo<Project, $this> */
    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class)->withTrashed();   // history keeps a deleted project
    }

    /** @return BelongsTo<Extra, $this> the storage class (SSD, HDD…) */
    public function storageClass(): BelongsTo
    {
        return $this->belongsTo(Extra::class, 'storage_class_id');
    }
}
