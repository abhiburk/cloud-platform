<?php

declare(strict_types=1);

namespace Modules\Infrastructure\Contracts;

/** A public IP acquired on a network (CloudStack: Allocating, then Allocated), pointed at a machine by static NAT or not. */
final readonly class PublicIp
{
    public function __construct(public string $id, public ?string $address, public string $state, public ?string $staticNatVirtualMachineId = null) {}
}
