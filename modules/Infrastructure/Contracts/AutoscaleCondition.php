<?php

declare(strict_types=1);

namespace Modules\Infrastructure\Contracts;

/** A condition of an autoscale policy: a counter compared with a threshold (docs/MACHINE_AUTOSCALING.md). */
final readonly class AutoscaleCondition
{
    public function __construct(
        public string $counterId,       // the cloud's counter (listCounters)
        public string $operator,        // EQ | GT | LT | GE | LE
        public int $threshold,
        public ?string $id = null,      // the cloud's condition, once made
    ) {}
}
