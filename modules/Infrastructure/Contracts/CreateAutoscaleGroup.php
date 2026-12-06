<?php

declare(strict_types=1);

namespace Modules\Infrastructure\Contracts;

/** A new autoscale group: what its machines are, the load balancer rule it fills, its size and rules. */
final readonly class CreateAutoscaleGroup
{
    public function __construct(
        public string $name,
        public string $zoneId,
        public string $computeOfferingId,
        public string $templateId,
        public string $networkId,
        public string $lbRuleId,
        public int $minMembers,
        public int $maxMembers,
        public AutoscaleRule $scaleUp,
        public AutoscaleRule $scaleDown,
        public ?string $sshPublicKey = null,
        public ?int $rootDiskGb = null,
        public int $quietSeconds = 300,
        public int $intervalSeconds = 30,
    ) {}
}
