<?php

declare(strict_types=1);

namespace Modules\Storage\Listeners;

use App\Models\User;
use Modules\Compute\Domain\Machine;
use Modules\Compute\Events\MachineDeployed;
use Modules\Organizations\Domain\Organization;
use Modules\Storage\Application\Volumes;
use Modules\Storage\Domain\Volume;
use Modules\Storage\Domain\VolumeStatus;
use Throwable;

/**
 * A machine runs: its boot disk (the provider's ROOT volume) is recorded, attached and billed from now, and the volumes
 * ordered with it are created and attached (already checked against the wallet and limits with the order).
 */
final readonly class CreateDisksOfDeployedMachine
{
    public function __construct(private Volumes $volumes) {}

    public function handle(MachineDeployed $event): void
    {
        $machine = Machine::query()->find($event->machineId);
        $organization = $machine === null ? null : Organization::query()->find($machine->organization_id);
        if ($machine === null || $organization === null) {
            return;
        }
        if ($machine->boot_disk_gb !== null && $machine->boot_disk_price_reference !== null
            && ! Volume::query()->where('machine_id', $machine->id)->where('kind', 'boot')->exists()) {
            $boot = Volume::query()->create([
                'organization_id' => $machine->organization_id, 'project_id' => $machine->project_id, 'name' => "{$machine->name}-boot", 'kind' => 'boot', 'region_id' => $machine->region_id,
                'size_gb' => $machine->boot_disk_gb, 'billing_cycle' => $machine->billing_cycle, 'paid_monthly' => $machine->paid_monthly, 'price_reference' => $machine->boot_disk_price_reference,
                'status' => VolumeStatus::Attached, 'machine_id' => $machine->id, 'device_id' => 0, 'provider_volume_id' => $event->rootVolumeId,
                'ready_at' => now(), 'created_by' => $machine->created_by,
            ]);
            $this->volumes->refresh($boot);   // registers it in CloudBill
        }
        $user = $machine->created_by === null ? null : User::query()->find($machine->created_by);
        foreach ($machine->extra_volumes ?? [] as $n => $gb) {
            try {
                $this->volumes->create($organization, $user ?? throw new \LogicException('No one ordered this machine.'), ['name' => "{$machine->name}-data-".($n + 1),
                    'region_id' => $machine->region_id, 'size_gb' => (int) $gb, 'billing_cycle' => $machine->billing_cycle, 'paid_monthly' => $machine->paid_monthly, 'virtual_machine_id' => $machine->id, 'project_id' => $machine->project_id], prechecked: true);
            } catch (Throwable $exception) {
                report($exception);
            }
        }
        $machine->forceFill(['extra_volumes' => null])->save();
    }
}
