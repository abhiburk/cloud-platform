<?php

declare(strict_types=1);

namespace Modules\Compute\Events;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * A machine is gone. Its data volumes survive it (detached) and keep being billed until they are deleted; Storage
 * updates its records.
 */
final class MachineDestroyed
{
    use Dispatchable;

    public function __construct(public readonly string $machineId) {}
}
