<?php

declare(strict_types=1);

namespace Modules\Infrastructure\Contracts;

/** A new autoscale group: what its machines are, the load balancer rule it fills, its size and policies. */
final readonly class CreateAutoscaleGroup
{
    /**
     * @param  list<AutoscalePolicy>  $policies  at least one ScaleUp and one ScaleDown
     * @param  list<string>  $sshPublicKeys
     * @param  list<string>  $affinityGroupIds  the cloud's
     */
    public function __construct(
        public string $name,
        public string $zoneId,
        public string $computeOfferingId,
        public string $templateId,
        public string $networkId,
        public string $lbRuleId,
        public int $minMembers,
        public int $maxMembers,
        public array $policies,
        public array $sshPublicKeys = [],
        public array $affinityGroupIds = [],
        public ?string $userData = null,      // as written; sent base64
        public ?int $rootDiskGb = null,
        public int $expungeGraceSeconds = 30,
        public int $intervalSeconds = 30,
    ) {}
}
