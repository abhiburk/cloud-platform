<?php

declare(strict_types=1);

namespace Modules\Infrastructure\Contracts;

/** An autoscale group as the cloud reports it (docs/MACHINE_AUTOSCALING.md). */
final readonly class AutoscaleGroup
{
    /**
     * @param  list<AutoscalePolicy>  $policies
     * @param  list<AutoscaleMember>  $members
     */
    public function __construct(
        public string $id,
        public string $name,
        public string $state,           // enabled | disabled | scaling…
        public int $minMembers,
        public int $maxMembers,
        public int $intervalSeconds,
        public ?string $lbRuleId,
        public array $policies,
        public array $members,
    ) {}
}
