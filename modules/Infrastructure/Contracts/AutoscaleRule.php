<?php

declare(strict_types=1);

namespace Modules\Infrastructure\Contracts;

/** When an autoscale group grows or shrinks (docs/MACHINE_AUTOSCALING.md): its members' average CPU or memory, above or below a %, for a while. */
final readonly class AutoscaleRule
{
    public function __construct(
        public string $metric,          // cpu | memory
        public string $operator,        // GT (scale up) | LT (scale down)
        public int $threshold,          // %
        public int $durationSeconds,
    ) {}
}
