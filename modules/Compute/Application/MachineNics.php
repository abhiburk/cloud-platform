<?php

declare(strict_types=1);

namespace Modules\Compute\Application;

use App\Models\User;
use Illuminate\Validation\ValidationException;
use Modules\Compute\Domain\Machine;
use Modules\Compute\Domain\MachineEvent;
use Modules\Compute\Domain\MachineStatus;
use Modules\Infrastructure\Application\Connections;
use Modules\Infrastructure\Contracts\AsyncJob;
use Modules\Infrastructure\Contracts\ProviderError;
use Modules\Infrastructure\Contracts\VmNic;
use Modules\Network\Domain\Network;
use Modules\Network\Domain\NetworkStatus;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * A machine's network interfaces (as CloudStack's NICs tab): read from the cloud; another of the organization's networks
 * added (addNicToVirtualMachine), one removed (not the default), or made the default (its network becomes the
 * machine's network here). Each a job of the machine; only networks of its region and its cloud account or project.
 */
final readonly class MachineNics
{
    public function __construct(private Connections $connections) {}

    /** @return list<array{nic: VmNic, network: Network|null}> */
    public function of(Machine $machine): array
    {
        if ($machine->provider_vm_id === null || in_array($machine->status, [MachineStatus::Destroyed, MachineStatus::Failed], true)) {
            return [];
        }
        $nics = $this->connections->forRegion($machine->region_id)->nics($machine->provider_vm_id);
        $networks = Network::query()->where('organization_id', $machine->organization_id)->whereIn('provider_network_id', array_map(static fn (VmNic $n): string => $n->networkId, $nics))
            ->where('status', '!=', 'deleted')->get()->keyBy('provider_network_id');

        return array_map(static fn (VmNic $n): array => ['nic' => $n, 'network' => $networks->get($n->networkId)], $nics);
    }

    public function add(Machine $machine, string $networkId, ?string $ipAddress, User $user): Machine
    {
        $this->ready($machine);
        $network = Network::query()->where('organization_id', $machine->organization_id)->where('region_id', $machine->region_id)
            ->whereIn('status', [NetworkStatus::Allocated, NetworkStatus::Implemented])->whereIn('kind', ['isolated', 'l2', 'shared', 'vpc_tier'])->find($networkId);
        if ($network === null || $network->isProvisioning()) {
            throw ValidationException::withMessages(['network_id' => 'Choose one of your networks in this machine\'s region.']);
        }
        if ($network->kind !== 'shared' && ($network->provider_account !== $machine->provider_account || $network->provider_project !== $machine->provider_project)) {
            throw ValidationException::withMessages(['network_id' => "{$network->name} is in another cloud account or project than the machine, so it can't join it."]);
        }
        if (collect($this->of($machine))->contains(fn (array $n): bool => $n['nic']->networkId === $network->provider_network_id)) {
            throw ValidationException::withMessages(['network_id' => "The machine is already on {$network->name}."]);
        }

        return $this->start($machine, fn () => $this->connections->forRegion($machine->region_id)->addNic((string) $machine->provider_vm_id, $network->provider_network_id, $ipAddress),
            'add_nic', ['action' => 'add', 'network_id' => $network->id], "Added {$network->name}", $user, 'network_id');
    }

    public function remove(Machine $machine, string $nicId, User $user): Machine
    {
        $this->ready($machine);
        $found = collect($this->of($machine))->first(fn (array $n): bool => $n['nic']->id === $nicId) ?? throw new NotFoundHttpException;
        if ($found['nic']->isDefault) {
            throw new ConflictHttpException('This is its default network: make another one the default first.');
        }

        return $this->start($machine, fn () => $this->connections->forRegion($machine->region_id)->removeNic((string) $machine->provider_vm_id, $nicId),
            'remove_nic', ['action' => 'remove', 'network_id' => $found['network']?->id], 'Removed '.($found['network']->name ?? 'a network'), $user, 'nic');
    }

    public function makeDefault(Machine $machine, string $nicId, User $user): Machine
    {
        $this->ready($machine);
        $found = collect($this->of($machine))->first(fn (array $n): bool => $n['nic']->id === $nicId) ?? throw new NotFoundHttpException;
        if ($found['nic']->isDefault) {
            return $machine;
        }

        return $this->start($machine, fn () => $this->connections->forRegion($machine->region_id)->setDefaultNic((string) $machine->provider_vm_id, $nicId),
            'default_nic', ['action' => 'default', 'network_id' => $found['network']?->id], 'Default network: '.($found['network']->name ?? 'another network'), $user, 'nic');
    }

    private function ready(Machine $machine): void
    {
        if (! in_array($machine->status, [MachineStatus::Running, MachineStatus::Stopped], true) || $machine->pending_operation !== null || $machine->provider_vm_id === null) {
            throw new ConflictHttpException('The machine is busy. Try again when it has finished.');
        }
    }

    /**
     * @param  callable(): AsyncJob  $call
     * @param  array{action: string, network_id: string|null}  $pending
     */
    private function start(Machine $machine, callable $call, string $operation, array $pending, string $what, User $user, string $field): Machine
    {
        try {
            $job = $call();
        } catch (ProviderError $error) {
            throw ValidationException::withMessages([$field => $error->getMessage()]);
        }
        $machine->forceFill(['pending_operation' => $operation, 'provider_job_id' => $job->id, 'pending_nic' => $pending, 'failure_message' => null])->save();
        MachineEvent::query()->create(['machine_id' => $machine->id, 'action' => $operation, 'outcome' => 'requested', 'message' => $what, 'user_id' => $user->id]);

        return $machine;
    }
}
