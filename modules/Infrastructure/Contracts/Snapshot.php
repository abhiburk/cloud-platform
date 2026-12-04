<?php

declare(strict_types=1);

namespace Modules\Infrastructure\Contracts;

/** A volume snapshot as the provider reports it. States follow CloudStack: Creating, BackedUp, Error, Destroyed. */
final readonly class Snapshot
{
    public function __construct(
        public string $id,
        public string $volumeId,
        public string $state,
        public int $sizeGb,
        public ?string $name = null,
        /** ISO 8601, when it was taken. */
        public ?string $createdAt = null,
    ) {}
}
