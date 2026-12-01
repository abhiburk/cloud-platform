<?php

declare(strict_types=1);

namespace Modules\Infrastructure\Contracts;

/**
 * An isolated guest network as the provider reports it. States follow CloudStack: Allocated (created, nothing running),
 * Implemented (virtual router running, source NAT address held), Destroyed.
 */
final readonly class Network
{
    public function __construct(
        public string $id,
        public string $name,
        public string $zoneId,
        public string $offeringId,
        public string $cidr,
        public string $gateway,
        public string $state,
        public ?string $sourceNatIp,
    ) {}
}
