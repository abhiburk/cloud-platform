<?php

declare(strict_types=1);

namespace Modules\Infrastructure\Contracts;

/** A Kubernetes version the cloud can run (CloudStack listKubernetesSupportedVersions). */
final readonly class KubernetesVersion
{
    public function __construct(
        public string $id,
        public string $name,
        public string $semanticVersion,
        public int $minCpu,
        public int $minMemoryMb,
        public bool $supportsHa,
        public bool $supportsAutoscaling,
        public bool $enabled,
        public bool $ready,
        public ?string $zoneId,
    ) {}
}
