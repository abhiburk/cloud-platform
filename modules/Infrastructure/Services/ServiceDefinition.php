<?php

declare(strict_types=1);

namespace Modules\Infrastructure\Services;

use Modules\Infrastructure\Providers\Setting;

/**
 * One cloud feature the platform implements (docs/ADMIN_PLAN.md §3a): how it can be billed, its billable units, what it
 * needs, and which providers have it. The tenant decides whether it is offered and whether each unit is free or billed.
 */
final readonly class ServiceDefinition
{
    /**
     * @param  'plans'|'units'|'free'  $billing  plans: billed by the plan or class the customer picks; units: each unit
     *                                           free or billed; free: configuration only, nothing to bill
     * @param  array<string, string>  $units  unit key => label (for 'units'), e.g. ['ip_hour' => 'Per IP, per hour']
     * @param  list<string>  $requires  services it builds on (offered only with them)
     * @param  list<string>  $providers  provider codes that have it
     * @param  list<Setting>  $settings  the service's choices in a region (from that zone's inventory)
     * @param  bool  $standalone  may be served by another connection than the region's (object storage); the others
     *                            must share the region's cloud and zone to work together
     */
    public function __construct(
        public string $key,
        public string $label,
        public string $category,
        public string $description,
        public string $billing,
        public array $units = [],
        public bool $usuallyBilled = false,
        public array $requires = [],
        public array $providers = ['cloudstack'],
        public array $settings = [],
        public bool $standalone = false,
    ) {}
}
