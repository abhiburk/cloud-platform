<?php

declare(strict_types=1);

namespace Modules\Infrastructure\Contracts;

/** One of a machine's network interfaces in the cloud: which network, its address, and whether it is the default. */
final readonly class VmNic
{
    public function __construct(
        public string $id,
        public string $networkId,
        public ?string $ipAddress,
        public ?string $macAddress,
        public bool $isDefault,
    ) {}
}
