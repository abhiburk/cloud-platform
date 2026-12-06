<?php

declare(strict_types=1);

namespace Modules\ObjectStorage\Application;

use Illuminate\Support\Facades\DB;
use Modules\Quotas\Application\QuotaRegistry;
use Modules\Quotas\Domain\QuotaResource;
use Modules\Quotas\Domain\QuotaUnit;

/** Buckets in the limits (10 per tier to start), counted over buckets that exist. */
final class BucketQuotas
{
    public static function register(QuotaRegistry $registry): void
    {
        $registry->register(new QuotaResource('storage.buckets', 'Buckets', 'buckets', QuotaUnit::Count, 'Storage', true,
            static fn (string $org, ?string $project, ?string $region): int => DB::table('buckets')->where('organization_id', $org)->whereNotIn('status', ['deleted', 'failed'])
                ->when($project !== null, fn ($q) => $q->where('project_id', $project))->when($region !== null, fn ($q) => $q->where('region_id', $region))->count(), 45));
    }
}
