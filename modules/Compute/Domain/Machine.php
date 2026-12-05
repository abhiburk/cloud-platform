<?php

declare(strict_types=1);

namespace Modules\Compute\Domain;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Modules\Billing\Application\PriceReference;
use Modules\Catalog\Domain\Image;
use Modules\Catalog\Domain\Region;
use Modules\Catalog\Domain\Size;
use Modules\Network\Domain\SecurityGroup;
use Modules\Organizations\Domain\Project;

/**
 * A virtual machine an organization runs, and where it stands with the provider and with CloudBill.
 *
 * @property list<string>|null $pending_affinity the affinity groups a change is setting
 * @property array{action: string, network_id: string|null}|null $pending_nic the NIC change its cloud job is making
 * @property string|null $reinstall_image_id the image a reinstall is putting on it
 * @property string|null $pending_ssh_key_id the key a reset is putting on it
 * @property string|null $display_name free text shown instead of the hostname (name)
 * @property CarbonImmutable|null $missing_since when the cloud was first seen without it (platform:cloud:reconcile)
 * @property string|null $provider_project the cloud project it was made in (null: the account itself)
 * @property string|null $provider_account the cloud account that owns it (its network's; null: the connection's own)
 * @property string $id
 * @property string $organization_id
 * @property string $project_id
 * @property-read Project $project
 * @property string $name
 * @property string $region_id
 * @property string $image_id
 * @property string $size_id
 * @property int $cpu its vCPUs (its plan's, or chosen on a custom plan)
 * @property int $memory_mb its memory (its plan's, or chosen on a custom plan)
 * @property string|null $ssh_key_id
 * @property string|null $ssh_key_name
 * @property string|null $network_id
 * @property int|null $boot_disk_gb
 * @property string|null $resize_to_size_id
 * @property array{offering: string, charge_type: string, meter: string|null, billing_cycle: string|null, unit: string|null, quantity?: string}|null $boot_disk_price_reference
 * @property list<int>|null $extra_volumes
 * @property bool $public_ipv4
 * @property array{offering: string, charge_type: string, meter: string|null, billing_cycle: string|null, unit: string, quantity?: string} $price_reference
 * @property array{offering: string, charge_type: string, meter: string|null, billing_cycle: string|null, unit: string, quantity?: string}|null $ip_price_reference
 * @property array{offering: string, charge_type: string, meter: string|null, billing_cycle: string|null, unit: string, quantity?: string}|null $licence_price_reference
 * @property string|null $licence_name
 * @property string $billing_cycle
 * @property bool $paid_monthly
 * @property string|null $scheduled_size_id
 * @property CarbonImmutable|null $scheduled_resize_at
 * @property bool $scheduled_restart
 * @property string|null $scheduled_by
 * @property int $billing_version
 * @property array{offering: string, charge_type: string, meter: string|null, billing_cycle: string|null, unit: string, quantity?: string}|null $memory_price_reference a custom plan's memory, billed apart (compute.memory)
 * @property int|null $resize_to_cpu
 * @property int|null $resize_to_memory_mb
 * @property array{billing_cycle: string, paid_monthly?: bool, version: int, at: string, price_reference: array{offering: string, charge_type: string, meter: string|null, billing_cycle: string|null, unit: string, quantity?: string}, ip_price_reference: array{offering: string, charge_type: string, meter: string|null, billing_cycle: string|null, unit: string, quantity?: string}|null, licence_price_reference: array{offering: string, charge_type: string, meter: string|null, billing_cycle: string|null, unit: string, quantity?: string}|null, memory_price_reference?: array{offering: string, charge_type: string, meter: string|null, billing_cycle: string|null, unit: string, quantity?: string}|null}|null $pending_billing_change
 * @property MachineStatus $status
 * @property string|null $pending_operation
 * @property string|null $provider_vm_id
 * @property string|null $provider_job_id
 * @property string|null $public_ip
 * @property string|null $private_ip
 * @property string|null $failure_message
 * @property string|null $created_by
 * @property CarbonImmutable|null $running_since
 * @property CarbonImmutable|null $state_checked_at when its state was last compared with the cloud's
 * @property string|null $billing_switch_to a billing cycle scheduled for the end of the term
 * @property CarbonImmutable|null $billing_switch_at when it is made (shortly before the term renews)
 * @property CarbonImmutable|null $billed_at
 * @property CarbonImmutable|null $destroyed_at
 * @property CarbonImmutable|null $billing_ended_at
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 * @property-read Region $region
 * @property-read Image $image
 * @property-read Size $size
 * @property string|null $marketplace_app_id the marketplace app it was made from (docs/MARKETPLACE.md)
 * @property int|null $marketplace_app_version the version of the app's script it got
 * @property string|null $backup_plan_id
 * @property 'enabling'|'on'|'backing_up'|'disabling'|null $backup_status
 * @property string|null $backup_job_id
 * @property array{offering: string, charge_type: string, meter: string|null, billing_cycle: string|null, unit: string, quantity?: string}|null $backup_price_reference
 * @property string|null $backup_failure
 * @property CarbonImmutable|null $backups_synced_at
 * @property array{out?: array{offering: string, meter: string, billed_at: string}, in?: array{offering: string, meter: string, billed_at: string}, ended_at?: string}|null $bandwidth_billing
 * @property string|null $iso_id the ISO in its CD drive (the cloud's id)
 * @property string|null $iso_name
 * @property 'attaching'|'attached'|'detaching'|null $iso_status
 * @property string|null $iso_job_id
 * @property string|null $iso_failure
 * @property bool $stopped_for_enforcement stopped by a CloudBill suspension; a resume starts it again
 */
class Machine extends Model
{
    use HasUuids;

    protected $guarded = ['id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['pending_affinity' => 'array', 'pending_nic' => 'array', 'missing_since' => 'immutable_datetime', 'bandwidth_billing' => 'array', 'backup_price_reference' => 'array', 'backups_synced_at' => 'immutable_datetime', 'paid_monthly' => 'boolean', 'stopped_for_enforcement' => 'boolean', 'scheduled_resize_at' => 'immutable_datetime', 'scheduled_restart' => 'boolean', 'status' => MachineStatus::class, 'public_ipv4' => 'boolean', 'price_reference' => 'array', 'ip_price_reference' => 'array', 'licence_price_reference' => 'array', 'memory_price_reference' => 'array', 'resize_to_cpu' => 'integer', 'resize_to_memory_mb' => 'integer', 'boot_disk_price_reference' => 'array', 'extra_volumes' => 'array', 'boot_disk_gb' => 'integer', 'pending_billing_change' => 'array', 'billing_version' => 'integer', 'billing_switch_at' => 'immutable_datetime',
            'running_since' => 'immutable_datetime', 'state_checked_at' => 'immutable_datetime', 'billed_at' => 'immutable_datetime', 'destroyed_at' => 'immutable_datetime',
            'billing_ended_at' => 'immutable_datetime', 'created_at' => 'immutable_datetime', 'updated_at' => 'immutable_datetime'];
    }

    /** @return BelongsTo<Region, $this> */
    public function region(): BelongsTo
    {
        return $this->belongsTo(Region::class);
    }

    /** @return BelongsTo<Image, $this> */
    public function image(): BelongsTo
    {
        return $this->belongsTo(Image::class);
    }

    /** @return BelongsTo<Size, $this> the size of a resize scheduled for the end of the year */
    public function scheduledSize(): BelongsTo
    {
        return $this->belongsTo(Size::class, 'scheduled_size_id');
    }

    /** @return BelongsTo<Size, $this> */
    public function size(): BelongsTo
    {
        return $this->belongsTo(Size::class);
    }

    /** @return HasMany<MachineAddon, $this> */
    public function addons(): HasMany
    {
        return $this->hasMany(MachineAddon::class);
    }

    /** @return HasMany<MachineEvent, $this> */
    public function events(): HasMany
    {
        return $this->hasMany(MachineEvent::class);
    }

    /** @param  array{offering: string, charge_type: string, meter?: string|null, billing_cycle?: string|null, unit: string, quantity?: string}|null  $stored */
    public static function reference(?array $stored): ?PriceReference
    {
        return PriceReference::fromArray($stored);
    }

    /** @return array{offering: string, charge_type: string, meter: string|null, billing_cycle: string|null, unit: string, quantity: string} */
    public static function store(PriceReference $reference): array
    {
        return $reference->toArray();
    }

    /** @return BelongsTo<Project, $this> */
    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class)->withTrashed();   // history keeps a deleted project
    }

    /** @return BelongsToMany<AffinityGroup, $this> */
    public function affinityGroups(): BelongsToMany
    {
        return $this->belongsToMany(AffinityGroup::class, 'machine_affinity_groups');
    }

    /** @return BelongsToMany<SecurityGroup, $this> */
    public function securityGroups(): BelongsToMany
    {
        return $this->belongsToMany(SecurityGroup::class, 'machine_security_groups');
    }
}
