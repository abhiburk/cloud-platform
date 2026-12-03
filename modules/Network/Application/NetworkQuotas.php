<?php

declare(strict_types=1);

namespace Modules\Network\Application;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Modules\Compute\Application\ComputeQuotas;
use Modules\Quotas\Application\QuotaRegistry;
use Modules\Quotas\Domain\QuotaResource;
use Modules\Quotas\Domain\QuotaUnit;

/** Networking's limitable resources: networks, and public IPv4 addresses (one per machine that has one). */
final class NetworkQuotas
{
    public static function register(QuotaRegistry $registry): void
    {
        $registry->register(new QuotaResource('network.networks', 'Networks', 'networks', QuotaUnit::Count, 'Networking', true,
            fn (string $org, ?string $project, ?string $region): int => DB::table('networks')->where('organization_id', $org)->where('status', '!=', 'deleted')->where('kind', '!=', 'shared')
                ->when($project !== null, fn (Builder $q) => $q->where('project_id', $project))
                ->when($region !== null, fn (Builder $q) => $q->where('region_id', $region))->count(), 80));
        $registry->register(new QuotaResource('network.vpcs', 'VPCs', 'VPCs', QuotaUnit::Count, 'Networking', true,
            fn (string $org, ?string $project, ?string $region): int => DB::table('vpcs')->where('organization_id', $org)->whereNotIn('status', ['deleted', 'failed'])
                ->when($project !== null, fn (Builder $q) => $q->where('project_id', $project))
                ->when($region !== null, fn (Builder $q) => $q->where('region_id', $region))->count(), 85));
        $registry->register(new QuotaResource('network.public_ipv4', 'Public IPv4 addresses', 'public IPv4 addresses', QuotaUnit::Count, 'Networking', true,
            fn (string $org, ?string $project, ?string $region): int => ComputeQuotas::live($org, $project, $region)->where('machines.public_ipv4', true)->count()
                + DB::table('public_ips')->join('networks', 'networks.id', '=', 'public_ips.network_id')->where('public_ips.organization_id', $org)
                    ->whereNotNull('public_ips.price_reference')->whereIn('public_ips.status', ['acquiring', 'ready', 'releasing'])
                    ->when($project !== null, fn ($q) => $q->where('networks.project_id', $project))->when($region !== null, fn ($q) => $q->where('networks.region_id', $region))->count(), 90));
    }
}
