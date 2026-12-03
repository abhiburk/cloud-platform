<?php

declare(strict_types=1);

namespace Modules\Compute\Listeners;

use Modules\Compute\Domain\Machine;
use Modules\Compute\Domain\MachineStatus;
use Modules\Network\Events\PublicIpReady;

/** The machine's public IPv4 is the address its public IP was given (docs/NETWORKING.md, N2). */
final class RecordPublicIp
{
    public function handle(PublicIpReady $event): void
    {
        Machine::query()->whereKey($event->machineId)->whereNotIn('status', [MachineStatus::Destroyed, MachineStatus::Failed])->update(['public_ip' => $event->address]);
    }
}
