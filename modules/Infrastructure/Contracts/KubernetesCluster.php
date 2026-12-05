<?php

declare(strict_types=1);

namespace Modules\Infrastructure\Contracts;

/** A Kubernetes cluster as the cloud reports it (CloudStack listKubernetesClusters), with its nodes. */
final readonly class KubernetesCluster
{
    /** @param  list<KubernetesNode>  $nodes */
    public function __construct(
        public string $id,
        public string $name,
        public string $state,
        public string $zoneId,
        public ?string $versionId,
        public ?string $versionName,
        public int $workers,
        public int $controlNodes,
        public ?string $computeOfferingId,
        public ?string $networkId,
        public ?string $publicIpId,
        public ?string $publicIp,
        public ?string $endpoint,
        public bool $autoscaling,
        public ?int $minSize,
        public ?int $maxSize,
        public ?string $keypair,
        public array $nodes,
    ) {}
}
