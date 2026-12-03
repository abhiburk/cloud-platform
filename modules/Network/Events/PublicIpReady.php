<?php

declare(strict_types=1);

namespace Modules\Network\Events;

use Illuminate\Foundation\Events\Dispatchable;

/** A machine's public IP now points at it (static NAT): its address is the machine's public IPv4. */
final class PublicIpReady
{
    use Dispatchable;

    public function __construct(public readonly string $machineId, public readonly string $address) {}
}
