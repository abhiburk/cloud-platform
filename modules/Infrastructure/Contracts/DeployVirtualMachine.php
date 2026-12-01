<?php

declare(strict_types=1);

namespace Modules\Infrastructure\Contracts;

final readonly class DeployVirtualMachine
{
    public function __construct(
        public string $name,
        public string $zoneId,
        public string $templateId,
        public string $computeOfferingId,
        public ?string $sshPublicKey = null,
        public bool $publicIp = true,
        #[\SensitiveParameter] public ?string $password = null,
    ) {}
}
