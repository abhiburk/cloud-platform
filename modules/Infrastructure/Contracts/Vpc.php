<?php

declare(strict_types=1);

namespace Modules\Infrastructure\Contracts;

/** A VPC in the cloud: state Enabled once its router runs (CloudStack), with its source NAT address. */
final readonly class Vpc
{
    public function __construct(public string $id, public string $name, public string $zoneId, public string $cidr, public string $state, public ?string $sourceNatIp = null) {}
}
