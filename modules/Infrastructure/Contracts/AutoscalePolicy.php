<?php

declare(strict_types=1);

namespace Modules\Infrastructure\Contracts;

/** A scale-up or scale-down policy: acts when all its conditions hold for its duration, then waits its quiet time. */
final readonly class AutoscalePolicy
{
    /** @param  list<AutoscaleCondition>  $conditions */
    public function __construct(
        public string $action,          // ScaleUp | ScaleDown
        public string $name,
        public int $durationSeconds,
        public int $quietSeconds,
        public array $conditions,
        public ?string $id = null,      // the cloud's policy, once made
    ) {}
}
