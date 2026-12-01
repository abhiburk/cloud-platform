<?php

declare(strict_types=1);

namespace Modules\Infrastructure\Contracts;

/** A template for networks: the services its virtual router provides and whether outbound traffic is allowed by default. */
final readonly class NetworkOffering
{
    /** @param  list<string>  $services  e.g. Dhcp, Dns, SourceNat, StaticNat, PortForwarding, Firewall */
    public function __construct(
        public string $id,
        public string $code,
        public string $name,
        public string $description,
        public array $services,
        public bool $egressDefaultAllow,
    ) {}
}
