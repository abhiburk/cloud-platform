<?php

declare(strict_types=1);

namespace Modules\Storage\Listeners;

use Modules\Compute\Events\MachineDestroyed;
use Modules\Storage\Domain\Volume;
use Modules\Storage\Domain\VolumeStatus;

/** The provider detaches a destroyed machine's data volumes; they stay (and stay billed) until deleted. */
final class DetachFromDestroyedMachine
{
    public function handle(MachineDestroyed $event): void
    {
        Volume::query()->where('machine_id', $event->machineId)->update(['machine_id' => null, 'device_id' => null, 'status' => VolumeStatus::Available->value]);
        Volume::query()->where('attach_to_machine_id', $event->machineId)->update(['attach_to_machine_id' => null]);
    }
}
