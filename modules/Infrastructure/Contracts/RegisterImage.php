<?php

declare(strict_types=1);

namespace Modules\Infrastructure\Contracts;

/** A customer's template or ISO to register in one zone, from a URL (registerTemplate / registerIso) or to upload. */
final readonly class RegisterImage
{
    public function __construct(
        /** template | iso */
        public string $kind,
        public string $name,
        public ?string $description,
        public string $zoneId,
        /** The cloud's OS type (listOsTypes). */
        public string $osTypeId,
        /** QCOW2, RAW, VHD, OVA… for a template; ISO for an ISO. */
        public string $format,
        /** The zone's hypervisor (a template is made for one). */
        public ?string $hypervisor,
        /** Null for an upload. */
        public ?string $url = null,
        public ?string $checksum = null,
        public bool $passwordEnabled = false,
        public bool $sshKeyEnabled = true,
        public bool $bootable = true,
    ) {}
}
