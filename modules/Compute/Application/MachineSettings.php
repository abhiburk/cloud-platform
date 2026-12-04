<?php

declare(strict_types=1);

namespace Modules\Compute\Application;

use App\Models\User;
use Illuminate\Validation\ValidationException;
use Modules\Compute\Domain\Machine;
use Modules\Compute\Domain\MachineEvent;
use Modules\Compute\Domain\MachineStatus;
use Modules\Infrastructure\Application\Connections;
use Modules\Infrastructure\Contracts\ProviderError;
use Modules\Infrastructure\Domain\Connection;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * A machine's settings (CloudStack's VM details, e.g. rootDiskController): only those staff allow on its connection
 * (setting "VM settings customers may change"), changed while stopped. The cloud replaces the whole set, so every
 * other detail is sent back as it was.
 */
final readonly class MachineSettings
{
    public function __construct(private Connections $connections) {}

    /** @return list<array{key: string, value: string|null, options: list<string>}> the allowed settings, with their values and suggested values */
    public function of(Machine $machine): array
    {
        $allowed = $this->allowed($machine);
        if ($allowed === [] || $machine->provider_vm_id === null || in_array($machine->status, [MachineStatus::Destroyed, MachineStatus::Failed], true)) {
            return [];
        }
        $cloud = $this->connections->forRegion($machine->region_id);
        $values = $cloud->vmSettings($machine->provider_vm_id);
        $options = $cloud->vmSettingOptions($machine->provider_vm_id);

        return array_map(static fn (string $key): array => ['key' => $key, 'value' => $values[$key] ?? null, 'options' => $options[$key] ?? []], $allowed);
    }

    /** @param  array<string, string|null>  $changes  null clears a setting */
    public function update(Machine $machine, array $changes, User $user): void
    {
        if ($machine->status !== MachineStatus::Stopped || $machine->pending_operation !== null || $machine->provider_vm_id === null) {
            throw new ConflictHttpException('Stop the machine first: its settings change while it is stopped.');
        }
        $allowed = $this->allowed($machine);
        if (($refused = array_diff(array_keys($changes), $allowed)) !== []) {
            throw ValidationException::withMessages(['settings' => 'These settings can\'t be changed here: '.implode(', ', $refused).'.']);
        }
        $cloud = $this->connections->forRegion($machine->region_id);
        $current = $cloud->vmSettings($machine->provider_vm_id);
        $next = array_filter([...$current, ...$changes], static fn (?string $v): bool => $v !== null && $v !== '');
        try {
            $cloud->updateVmSettings($machine->provider_vm_id, $next);
        } catch (ProviderError $error) {
            throw ValidationException::withMessages(['settings' => $error->getMessage()]);
        }
        MachineEvent::query()->create(['machine_id' => $machine->id, 'action' => 'settings', 'outcome' => 'succeeded', 'user_id' => $user->id,
            'message' => implode(', ', array_map(static fn (string $k, ?string $v): string => $v === null ? "{$k} cleared" : "{$k} = {$v}", array_keys($changes), $changes))]);
    }

    /** @return list<string> */
    private function allowed(Machine $machine): array
    {
        $connection = Connection::query()->with('provider')->find($this->connections->connectionId($machine->region_id, 'virtual_machines'));
        $keys = $connection?->setting('vm_settings');

        $keys = is_array($keys) ? array_values(array_map('strval', $keys)) : [];
        sort($keys);

        return $keys;
    }
}
