<?php

declare(strict_types=1);

namespace App\Support;

use Modules\Billing\Contracts\ResourceTeardown;
use Modules\Compute\Application\Machines;
use Modules\Compute\Domain\Machine;
use Modules\Compute\Domain\MachineStatus;
use Modules\Marketplace\Application\AccountServices;
use Modules\Network\Application\Networks;
use Modules\Network\Domain\Network;
use Modules\Network\Domain\NetworkStatus;
use Modules\Storage\Application\Snapshots;
use Modules\Storage\Application\Volumes;
use Modules\Storage\Domain\Snapshot;
use Modules\Storage\Domain\Volume;
use Modules\Storage\Domain\VolumeStatus;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * A staff-approved termination: machines first (their boot disks and machine snapshots go with them, their data
 * volumes come free), then snapshots and data volumes, then networks. Anything busy is tried again on the next call.
 * Failed resources count as gone: the provider never made them.
 */
final readonly class OrganizationTeardown implements ResourceTeardown
{
    public function __construct(private Machines $machines, private Volumes $volumes, private Snapshots $snapshots, private Networks $networks, private AccountServices $services) {}

    public function tearDown(string $organizationId): bool
    {
        // Account services end at once (docs/ADDONS.md §2); machines' add-ons end with their machines.
        $this->services->endAll($organizationId);
        $machines = Machine::query()->where('organization_id', $organizationId)->whereNotIn('status', [MachineStatus::Destroyed, MachineStatus::Failed])->get();
        foreach ($machines as $machine) {
            if (in_array($machine->status, [MachineStatus::Running, MachineStatus::Stopped], true)) {
                $this->attempt(fn () => $this->machines->act($machine, 'destroy', null));
            }
        }
        if ($machines->isNotEmpty()) {
            return false;   // their volumes are still attached
        }

        $left = 0;
        foreach (Snapshot::query()->where('organization_id', $organizationId)->whereNotIn('status', ['deleted', 'failed'])->get() as $snapshot) {
            $left++;
            $this->attempt(fn () => $this->snapshots->delete($snapshot));
        }
        $volumes = Volume::query()->where('organization_id', $organizationId)->whereNotIn('status', [VolumeStatus::Deleted, VolumeStatus::Failed])->get();
        foreach ($volumes as $volume) {
            $left++;
            if ($volume->kind === 'data') {
                $this->attempt(fn () => $this->volumes->delete($volume));
            }
        }
        foreach (Network::query()->where('organization_id', $organizationId)->where('status', '!=', NetworkStatus::Deleted)->get() as $network) {
            $left++;
            $this->attempt(fn () => $this->networks->delete($network));
        }

        return $left === 0;
    }

    /** @param  \Closure(): mixed  $action */
    private function attempt(\Closure $action): void
    {
        try {
            $action();
        } catch (ConflictHttpException) {
        }
    }
}
