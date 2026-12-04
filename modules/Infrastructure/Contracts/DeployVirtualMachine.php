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
        /** The guest network it joins (CloudStack requires one in an advanced zone); null only for machines from before networks. */
        public ?string $networkId = null,
        /** The boot disk's size (CloudStack `rootdisksize`), for compute offerings without a disk; at least the template's minimum. */
        public ?int $rootDiskGb = null,
        /** Run once on first boot (cloud-init / cloudbase-init): plain text; drivers encode it as their API wants (CloudStack: base64 `userdata`). */
        #[\SensitiveParameter] public ?string $userData = null,
        /** For a custom compute offering: the plan's CPU and memory, sent with the machine. */
        public ?int $cpu = null,
        public ?int $memoryMb = null,
        /** @var list<string> security groups, on a network with them (none: the account's default group) */
        public array $securityGroupIds = [],
        /**
         * Deployed from an ISO ($templateId is the ISO): it boots from it onto an empty boot disk of this custom-size
         * disk offering ($rootDiskGb), on the zone's hypervisor.
         */
        public ?string $isoDiskOfferingId = null,
        public ?string $hypervisor = null,
    ) {}
}
