<?php

declare(strict_types=1);

namespace Modules\Infrastructure\Contracts;

/** What an autoscale condition can measure, for a network's load balancer provider (VirtualRouter, VpcVirtualRouter…). */
final readonly class AutoscaleCounter
{
    public function __construct(public string $id, public string $name, public string $source, public string $provider) {}
}
