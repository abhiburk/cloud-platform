<?php

declare(strict_types=1);

namespace Modules\Compute\Application;

use App\Models\User;
use Modules\Compute\Domain\Machine;
use Modules\Compute\Domain\MachineEvent;
use Modules\Compute\Domain\MachineStatus;
use Modules\Infrastructure\Application\Connections;
use Modules\Infrastructure\Contracts\ProviderError;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * A running machine's console in the browser (CloudStack's createConsoleEndpoint): a short-lived URL with its own token,
 * made each time it is asked for, so a copied URL soon stops working. Each one is in the machine's activity.
 */
final readonly class MachineConsole
{
    public function __construct(private Connections $connections) {}

    public function url(Machine $machine, User $user, ?string $clientAddress): string
    {
        if ($machine->status !== MachineStatus::Running || $machine->provider_vm_id === null) {
            throw new ConflictHttpException('The console opens on a running machine.');
        }
        try {
            $url = $this->connections->forRegion($machine->region_id)->consoleUrl($machine->provider_vm_id, $clientAddress);
        } catch (ProviderError $error) {
            throw new ConflictHttpException($error->getMessage());
        }
        MachineEvent::query()->create(['machine_id' => $machine->id, 'action' => 'console', 'outcome' => 'succeeded', 'message' => null, 'user_id' => $user->id]);

        return $url;
    }
}
