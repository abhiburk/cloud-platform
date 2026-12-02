<?php

declare(strict_types=1);

namespace Modules\Quotas\Domain;

use Closure;

/**
 * One thing an organization's use of can be limited (machines, vCPUs, GB of disk, snapshots, a VPC, backups…). The
 * module that owns it registers it with the QuotaRegistry and counts its use from the portal's own records, never from
 * the cloud provider, so limits work the same on any provider.
 */
final readonly class QuotaResource
{
    /**
     * @param  string  $key  stable id, e.g. "compute.vcpus"
     * @param  string  $label  e.g. "vCPUs"
     * @param  string  $noun  for sentences, e.g. "vCPUs" or "GB of disk storage"
     * @param  string  $group  e.g. "Compute", for grouping on screens
     * @param  bool  $regional  whether its use can be counted per region (so a region can have its own limit)
     * @param  Closure(string, ?string, ?string): int  $counter  (organization id, project id or null, region id or null) → use now
     */
    public function __construct(
        public string $key,
        public string $label,
        public string $noun,
        public QuotaUnit $unit,
        public string $group,
        public bool $regional,
        public Closure $counter,
        public int $sort = 100,
    ) {}

    public function used(string $organizationId, ?string $projectId = null, ?string $regionId = null): int
    {
        return (int) ($this->counter)($organizationId, $projectId, $regionId);
    }
}
