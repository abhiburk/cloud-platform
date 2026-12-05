<?php

declare(strict_types=1);

namespace Modules\Infrastructure\Contracts;

/** What a new Kubernetes cluster is made of (CloudStack createKubernetesCluster, a CloudManaged cluster). */
final readonly class CreateKubernetesCluster
{
    public function __construct(
        public string $name,
        public string $zoneId,
        public string $versionId,
        public string $computeOfferingId,
        public int $workers,
        public int $controlNodes,
        public ?string $sshPublicKey = null,   // registered as the account's key pair
        public ?string $networkId = null,
        public ?int $rootDiskGb = null,
        public ?string $description = null,
    ) {}
}
