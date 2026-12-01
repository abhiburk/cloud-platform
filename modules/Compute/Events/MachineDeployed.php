<?php

declare(strict_types=1);

namespace Modules\Compute\Events;

use Illuminate\Foundation\Events\Dispatchable;

/** A new machine runs. Storage records its boot disk (the provider's ROOT volume) and creates the volumes ordered with it. */
final class MachineDeployed
{
    use Dispatchable;

    public function __construct(public readonly string $machineId, public readonly ?string $rootVolumeId) {}
}
