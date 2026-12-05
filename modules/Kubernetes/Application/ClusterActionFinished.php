<?php

declare(strict_types=1);

namespace Modules\Kubernetes\Application;

use Modules\Kubernetes\Domain\KubernetesCluster;

/** A cluster's create, start, stop, scale, upgrade or delete finished in the cloud (billing and emails follow it). */
final readonly class ClusterActionFinished
{
    public function __construct(public KubernetesCluster $cluster, public string $action, public bool $ok, public ?string $error) {}
}
