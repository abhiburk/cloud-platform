<?php

declare(strict_types=1);

namespace Modules\Infrastructure\Contracts;

/** One VM of a Kubernetes cluster: a control node, an etcd node or a worker. */
final readonly class KubernetesNode
{
    /** @param  'control'|'etcd'|'worker'  $role */
    public function __construct(
        public string $id,
        public string $name,
        public string $state,
        public string $role,
        public ?string $privateIp,
        public ?string $computeOfferingId,
    ) {}
}
