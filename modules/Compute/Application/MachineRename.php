<?php

declare(strict_types=1);

namespace Modules\Compute\Application;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Compute\Domain\Machine;
use Modules\Compute\Domain\MachineEvent;
use Modules\Compute\Domain\MachineStatus;
use Modules\Infrastructure\Application\Connections;
use Modules\Infrastructure\Contracts\ProviderError;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * A machine's names (CloudStack's updateVirtualMachine): its hostname (name), only while stopped as the cloud asks,
 * unique among the project's machines; and its display name, any time.
 */
final readonly class MachineRename
{
    public function __construct(private Connections $connections) {}

    public function rename(Machine $machine, ?string $name, ?string $displayName, bool $displayNameGiven, User $user): Machine
    {
        if ($machine->pending_operation !== null || $machine->provider_vm_id === null || ! in_array($machine->status, [MachineStatus::Running, MachineStatus::Stopped], true)) {
            throw new ConflictHttpException('The machine is busy. Try again when it has finished.');
        }
        $newName = $name !== null && $name !== $machine->name ? $name : null;
        $newDisplay = $displayNameGiven && $displayName !== $machine->display_name ? $displayName : null;
        $clearDisplay = $displayNameGiven && $displayName === null && $machine->display_name !== null;
        if ($newName === null && $newDisplay === null && ! $clearDisplay) {
            return $machine;
        }
        if ($newName !== null && $machine->status !== MachineStatus::Stopped) {
            throw ValidationException::withMessages(['name' => 'Stop the machine to change its hostname.']);
        }

        return DB::transaction(function () use ($machine, $newName, $newDisplay, $clearDisplay, $user): Machine {
            if ($newName !== null && Machine::query()->where('project_id', $machine->project_id)->where('name', $newName)->whereKeyNot($machine->id)
                ->whereNotIn('status', ['destroyed', 'failed'])->lockForUpdate()->exists()) {
                throw ValidationException::withMessages(['name' => 'This project already has a machine with this name.']);
            }
            try {
                $this->connections->forRegion($machine->region_id)->renameVirtualMachine((string) $machine->provider_vm_id, $newName,
                    $newDisplay ?? ($clearDisplay ? ($newName ?? $machine->name) : null));
            } catch (ProviderError $error) {
                throw ValidationException::withMessages([$newName !== null ? 'name' : 'display_name' => $error->getMessage()]);
            }
            $before = $machine->name;
            $machine->forceFill(array_filter(['name' => $newName, 'display_name' => $newDisplay], static fn ($v): bool => $v !== null)
                + ($clearDisplay ? ['display_name' => null] : []))->save();
            MachineEvent::query()->create(['machine_id' => $machine->id, 'action' => 'rename', 'outcome' => 'succeeded', 'user_id' => $user->id,
                'message' => $newName !== null ? "Hostname {$before} → {$newName}" : 'Display name changed']);

            return $machine;
        });
    }
}
