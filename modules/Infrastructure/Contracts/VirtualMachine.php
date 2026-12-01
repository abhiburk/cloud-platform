<?php

declare(strict_types=1);

namespace Modules\Infrastructure\Contracts;

/** A machine as the provider reports it. States follow CloudStack: Starting, Running, Stopping, Stopped, Destroyed, Error. */
final readonly class VirtualMachine
{
    public function __construct(
        public string $id,
        public string $name,
        public string $state,
        public string $zoneId,
        public string $templateId,
        public string $computeOfferingId,
        public ?string $publicIp,
        public ?string $privateIp,
        public ?string $networkId = null,
        /** Its ROOT volume (the boot disk) when it has one of its own (sizes without a disk). */
        public ?string $rootVolumeId = null,
    ) {}
}
