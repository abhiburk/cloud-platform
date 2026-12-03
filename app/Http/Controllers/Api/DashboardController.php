<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Modules\Compute\Domain\Machine;
use Modules\Organizations\Domain\Organization;
use Modules\Organizations\Domain\Permission;
use Modules\Organizations\Http\Membership;
use Modules\Quotas\Application\Quotas;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * The dashboard's resources in one answer, from the portal's own database (no CloudBill call): counts for the tiles
 * against the organization's limits, and the newest machines. The project picked (the member's current one) narrows
 * it, as on the lists; a member limited to some projects sees only theirs. Billing comes from the billing overview.
 */
final readonly class DashboardController
{
    public function __invoke(Request $request, Organization $organization): JsonResponse
    {
        $member = Membership::of($request, $organization);
        if (! $member->can(Permission::ViewResources)) {
            throw new AccessDeniedHttpException('Your role in this organization cannot see its resources.');
        }
        $allowed = $member->projectIds();
        $project = $member->current_project_id;
        // shortcut: reads the resource modules' tables directly, like Projects::counts; a contract if they leave this database.
        $scope = fn (string $table) => DB::table($table)->where("{$table}.organization_id", $organization->id)
            ->when($project !== null, fn ($q) => $q->where("{$table}.project_id", $project))
            ->when($allowed !== null, fn ($q) => $q->whereIn("{$table}.project_id", $allowed ?? []));

        $machines = $scope('machines')->whereNotIn('machines.status', ['destroyed', 'failed'])->join('catalog_sizes', 'catalog_sizes.id', '=', 'machines.size_id')
            ->selectRaw("count(*) as n, count(*) filter (where machines.status = 'stopped') as stopped, coalesce(sum(catalog_sizes.cpu), 0) as cpu")->first();
        $volumes = $scope('volumes')->whereNotIn('status', ['deleted', 'failed'])->selectRaw('count(*) as n, coalesce(sum(size_gb), 0) as gb')->first();
        $networks = $scope('networks')->where('networks.status', '!=', 'deleted')->join('catalog_regions', 'catalog_regions.id', '=', 'networks.region_id')
            ->selectRaw('count(*) as n, count(distinct networks.region_id) as regions')->first();
        $snapshots = $scope('snapshots')->whereNotIn('status', ['deleted', 'failed'])->selectRaw('count(*) as n, coalesce(sum(size_gb), 0) as gb')->first();
        $quotas = app(Quotas::class);
        $limits = ['max_machines' => $quotas->limit($organization->id, 'compute.machines'), 'max_vcpus' => $quotas->limit($organization->id, 'compute.vcpus'),
            'max_volume_gb' => $quotas->limit($organization->id, 'storage.disk_gb'), 'max_networks' => $quotas->limit($organization->id, 'network.networks')];
        $latest = Machine::query()->where('organization_id', $organization->id)->whereNotIn('status', ['destroyed', 'failed'])
            ->when($project !== null, fn ($q) => $q->where('project_id', $project))->when($allowed !== null, fn ($q) => $q->whereIn('project_id', $allowed ?? []))
            ->with(['size', 'region', 'image.operatingSystem'])->latest()->orderByDesc('id')->limit(5)->get();

        return new JsonResponse(['data' => ['object' => 'dashboard', 'project_id' => $project,
            'machines' => ['count' => (int) ($machines->n ?? 0), 'stopped' => (int) ($machines->stopped ?? 0), 'vcpus' => (int) ($machines->cpu ?? 0), 'max_vcpus' => $limits['max_vcpus'], 'max_machines' => $limits['max_machines']],
            'volumes' => ['count' => (int) ($volumes->n ?? 0), 'gb' => (int) ($volumes->gb ?? 0), 'max_gb' => $limits['max_volume_gb']],
            'networks' => ['count' => (int) ($networks->n ?? 0), 'regions' => (int) ($networks->regions ?? 0), 'max' => $limits['max_networks']],
            'snapshots' => ['count' => (int) ($snapshots->n ?? 0), 'gb' => (int) ($snapshots->gb ?? 0)],
            'latest_machines' => array_values($latest->map(static fn (Machine $m): array => ['id' => $m->id, 'name' => $m->name, 'status' => $m->status->value, 'busy' => $m->status->isBusy(),
                'size' => $m->size->name, 'region' => $m->region->name, 'country_code' => $m->region->country_code, 'public_ip' => $m->public_ip, 'private_ip' => $m->private_ip,
                'image' => ['name' => $m->image->name, 'os_family' => $m->image->os_family, 'icon_url' => $m->image->iconUrl()], 'created_at' => $m->created_at->toIso8601ZuluString()])->all())]]);
    }
}
