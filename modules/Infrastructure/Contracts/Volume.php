<?php

declare(strict_types=1);

namespace Modules\Infrastructure\Contracts;

/** A data disk as the provider reports it. States follow CloudStack: Allocated, Ready, Error, Destroy. */
final readonly class Volume
{
    public function __construct(
        public string $id,
        public string $name,
        public string $state,
        public string $zoneId,
        public int $sizeGb,
        public ?string $virtualMachineId,
        public ?int $deviceId,
    ) {}
}
