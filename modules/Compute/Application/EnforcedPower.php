<?php

declare(strict_types=1);

namespace Modules\Compute\Application;

use Modules\Billing\Contracts\MachinePower;
use Modules\Compute\Domain\Machine;
use Modules\Compute\Domain\MachineStatus;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/** Billing's enforcement acting on machines. A machine busy with something else is tried again on the next call. */
final readonly class EnforcedPower implements MachinePower
{
    public function __construct(private Machines $machines) {}

    public function stopAll(string $organizationId): bool
    {
        $stopped = true;
        $live = Machine::query()->where('organization_id', $organizationId)
            ->whereNotIn('status', [MachineStatus::Stopped, MachineStatus::Destroyed, MachineStatus::Failed])->get();
        foreach ($live as $machine) {
            $stopped = false;
            if ($machine->status === MachineStatus::Running) {
                // Marked first: a mark on a machine that never stopped is only cleared by the resume.
                Machine::query()->whereKey($machine->id)->update(['stopped_for_enforcement' => true]);
                try {
                    $this->machines->act($machine, 'stop', null);
                } catch (ConflictHttpException) {
                }
            }
        }

        return $stopped;
    }

    public function restartStopped(string $organizationId): bool
    {
        $done = true;
        foreach (Machine::query()->where('organization_id', $organizationId)->where('stopped_for_enforcement', true)->get() as $machine) {
            if ($machine->status->isBusy()) {
                $done = false;      // still stopping: started on the next call

                continue;
            }
            if ($machine->status === MachineStatus::Stopped) {
                try {
                    $this->machines->act($machine, 'start', null);
                } catch (ConflictHttpException) {
                    $done = false;

                    continue;
                }
            }
            Machine::query()->whereKey($machine->id)->update(['stopped_for_enforcement' => false]);
        }

        return $done;
    }
}
