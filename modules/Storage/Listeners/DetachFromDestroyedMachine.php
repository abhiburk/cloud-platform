<?php

declare(strict_types=1);

namespace Modules\Storage\Listeners;

use Modules\Compute\Events\MachineDestroyed;
use Modules\Storage\Application\Snapshots;
use Modules\Storage\Domain\Volume;
use Modules\Storage\Domain\VolumeStatus;

/** The provider detaches a destroyed machine's data volumes (they stay, billed, until deleted) and removes its machine snapshots. */
final class DetachFromDestroyedMachine
{
    public function handle(MachineDestroyed $event): void
    {
        // The boot disk goes with the machine (its billing ends); data volumes stay, detached and billed until deleted.
        Volume::query()->where('machine_id', $event->machineId)->where('kind', 'boot')
            ->update(['machine_id' => null, 'device_id' => null, 'status' => VolumeStatus::Deleted->value, 'removed_at' => now()]);
        Volume::query()->where('machine_id', $event->machineId)->update(['machine_id' => null, 'device_id' => null, 'status' => VolumeStatus::Available->value]);
        Volume::query()->where('attach_to_machine_id', $event->machineId)->update(['attach_to_machine_id' => null]);
        app(Snapshots::class)->machineDestroyed($event->machineId);
    }
}
