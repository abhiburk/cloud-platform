<?php

declare(strict_types=1);

namespace Modules\Compute\Http\Controllers;

use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Modules\Billing\Domain\BillingProfile;
use Modules\Compute\Application\AutoscaleBilling;
use Modules\Compute\Application\AutoscaleGroups;
use Modules\Compute\Domain\AutoscaleGroup;
use Modules\Compute\Http\AutoscaleGroupJson;
use Modules\Compute\Http\Requests\AutoscaleGroupRequest;
use Modules\Infrastructure\Contracts\ProviderError;
use Modules\Network\Application\LoadBalancers;
use Modules\Network\Domain\LoadBalancer;
use Modules\Network\Domain\Network;
use Modules\Network\Domain\NetworkStatus;
use Modules\Organizations\Application\Projects;
use Modules\Organizations\Domain\Organization;
use Modules\Organizations\Domain\Permission;
use Modules\Organizations\Http\Membership;
use Modules\Organizations\Http\ProjectScope;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Throwable;

/** Autoscale groups (docs/MACHINE_AUTOSCALING.md): options, list, create, show, change, pause/resume, delete, a member's console. */
final readonly class AutoscaleGroupController
{
    public function __construct(private AutoscaleGroups $groups, private AutoscaleBilling $billing) {}

    /**
     * What a group can be made on (zones, templates and plans come from the machine catalog): ready networks, each with
     * its load balancers free for a group and the counters its conditions can use.
     */
    public function options(Request $request, Organization $organization): JsonResponse
    {
        $this->authorize($request, $organization, Permission::ViewResources);
        $scope = Membership::of($request, $organization)->projectIds();
        $networks = ! LoadBalancers::offered() ? collect() : Network::query()->with('region')->where('organization_id', $organization->id)->where('status', NetworkStatus::Implemented)
            ->whereIn('kind', ['isolated', 'vpc_tier'])->when($scope !== null, fn ($q) => $q->whereIn('project_id', $scope))->orderBy('name')->limit(200)->get();
        $used = AutoscaleGroup::query()->whereNotIn('status', ['deleted', 'failed'])->whereNotNull('load_balancer_id')->pluck('load_balancer_id')->all();
        $lbs = LoadBalancer::query()->with('publicIp')->where('organization_id', $organization->id)->where('status', 'active')->whereNotIn('id', $used)
            ->whereDoesntHave('members', fn ($q) => $q->whereNotIn('status', ['removed', 'failed']))
            ->whereHas('publicIp', fn ($q) => $q->whereIn('network_id', $networks->pluck('id')))->get()->groupBy(fn (LoadBalancer $lb): string => $lb->publicIp->network_id);
        $counters = [];   // per zone and router kind: one cloud call each
        $countersOf = function (Network $n) use (&$counters): array {
            $key = "{$n->region_id}:{$n->kind}";
            if (! array_key_exists($key, $counters)) {
                try {
                    $counters[$key] = array_map(static fn ($c): array => ['id' => $c->id, 'name' => $c->name, 'source' => $c->source], $this->groups->counters($n));
                } catch (Throwable $e) {
                    report($e);
                    $counters[$key] = [];
                }
            }

            return $counters[$key];
        };

        return new JsonResponse(['data' => [
            'networks' => array_values($networks->map(static fn (Network $n): array => ['id' => $n->id, 'name' => $n->name, 'kind' => $n->kind, 'project_id' => $n->project_id,
                'cidr' => $n->cidr, 'region' => ['id' => $n->region_id, 'name' => $n->region->name],
                'load_balancers' => array_values(($lbs->get($n->id) ?? collect())->map(static fn (LoadBalancer $lb): array => ['id' => $lb->id, 'name' => $lb->name,
                    'address' => $lb->publicIp->address, 'public_port' => $lb->public_port, 'private_port' => $lb->private_port, 'algorithm' => $lb->algorithm,
                    'public_ip_id' => $lb->public_ip_id])->all()),
                /** What its conditions can measure (the cloud's counters for its router). */
                'counters' => $countersOf($n)])->all()),
            'max_members' => AutoscaleGroup::MAX_MEMBERS, 'default_disk_gb' => AutoscaleGroups::DEFAULT_DISK_GB]]);
    }

    public function index(Request $request, Organization $organization): JsonResponse
    {
        $this->authorize($request, $organization, Permission::ViewResources);
        $scope = Membership::of($request, $organization)->projectIds();
        $list = AutoscaleGroup::query()->with(['region', 'network', 'publicIp', 'loadBalancer', 'size', 'image'])->withCount('members')->where('organization_id', $organization->id)
            ->when($scope !== null, fn ($q) => $q->whereIn('project_id', $scope))
            ->where(fn ($q) => $q->whereNotIn('status', ['deleted', 'failed'])->orWhere('updated_at', '>', now()->subDays(7)))->latest()->limit(200)->get();

        $costs = $this->costs($organization, array_values($list->all()));

        return new JsonResponse(['data' => array_values($list->map(static fn (AutoscaleGroup $g): array => AutoscaleGroupJson::of($g, false, $costs[$g->id] ?? null))->all())]);
    }

    /** Creates a group (only while CloudBill says the account is ready: `billing.ready`). */
    public function store(AutoscaleGroupRequest $request, Organization $organization): JsonResponse
    {
        $this->authorize($request, $organization, Permission::ManageResources);
        $project = app(Projects::class)->resolve($organization, $request->filled('project_id') ? $request->string('project_id')->toString() : null, Membership::of($request, $organization))->id;
        $ids = static fn (string $key): array => array_values(array_map(strval(...), (array) $request->input($key, [])));
        $group = $this->groups->create($organization, $this->user($request), ['name' => $request->string('name')->toString(), 'project_id' => $project,
            'region_id' => $request->string('region_id')->toString(), 'image_id' => $request->string('image_id')->toString(), 'size_id' => $request->string('size_id')->toString(),
            'boot_disk_gb' => $request->filled('boot_disk_gb') ? $request->integer('boot_disk_gb') : null, 'network_id' => $request->string('network_id')->toString(),
            'load_balancer_id' => $request->string('load_balancer_id')->toString(), 'policies' => AutoscaleGroupRequest::policiesFrom($request),
            'ssh_key_ids' => $ids('ssh_key_ids'), 'affinity_group_ids' => $ids('affinity_group_ids'),
            'user_data' => $request->filled('user_data') ? $request->string('user_data')->toString() : null, 'expunge_grace_seconds' => $request->integer('expunge_grace_seconds'),
            'min_members' => $request->integer('min_members'), 'max_members' => $request->integer('max_members'), 'interval_seconds' => $request->integer('interval_seconds')]);

        return new JsonResponse(['data' => AutoscaleGroupJson::of($group->fresh() ?? $group)], 201);
    }

    public function show(Request $request, Organization $organization, string $group): JsonResponse
    {
        $this->authorize($request, $organization, Permission::ViewResources);

        $found = $this->find($request, $organization, $group);

        return new JsonResponse(['data' => AutoscaleGroupJson::of($found, true, $this->costs($organization, [$found])[$found->id] ?? null)]);
    }

    /** New size, polling interval and policies. */
    public function update(Request $request, Organization $organization, string $group): JsonResponse
    {
        $this->authorize($request, $organization, Permission::ManageResources);
        $request->validate(AutoscaleGroupRequest::bounds());
        $found = $this->groups->update($this->find($request, $organization, $group), $request->integer('min_members'), $request->integer('max_members'),
            $request->integer('interval_seconds'), AutoscaleGroupRequest::policiesFrom($request));

        return new JsonResponse(['data' => AutoscaleGroupJson::of($found, true)]);
    }

    /** Pauses or resumes scaling. */
    public function act(Request $request, Organization $organization, string $group, string $action): JsonResponse
    {
        $this->authorize($request, $organization, Permission::ManageResources);
        $found = $this->groups->setEnabled($this->find($request, $organization, $group), $action === 'resume');

        return new JsonResponse(['data' => AutoscaleGroupJson::of($found, true)]);
    }

    public function destroy(Request $request, Organization $organization, string $group): JsonResponse
    {
        $this->authorize($request, $organization, Permission::ManageResources);
        $found = $this->find($request, $organization, $group);
        if ($request->input('confirm_name') !== $found->name) {
            throw ValidationException::withMessages(['confirm_name' => "Type the group's name, {$found->name}, to confirm."]);
        }

        return new JsonResponse(['data' => AutoscaleGroupJson::of($this->groups->delete($found))]);
    }

    /** A running member's console. */
    public function console(Request $request, Organization $organization, string $group, string $member): JsonResponse
    {
        $this->authorize($request, $organization, Permission::ManageResources);
        $found = $this->find($request, $organization, $group);
        $vm = $found->members()->whereKey($member)->first() ?? throw new NotFoundHttpException;
        if ($vm->state !== 'Running') {
            throw new ConflictHttpException('The console opens on a running machine.');
        }
        try {
            $url = $this->groups->cloud($found)->consoleUrl($vm->provider_vm_id, $request->ip());
        } catch (ProviderError $error) {
            throw new ConflictHttpException($error->getMessage());
        }

        return new JsonResponse(['data' => ['object' => 'member_console', 'url' => $url]]);
    }

    /**
     * @param  list<AutoscaleGroup>  $groups
     * @return array<string, array<string, string>|null>
     */
    private function costs(Organization $organization, array $groups): array
    {
        $profile = BillingProfile::query()->where('organization_id', $organization->id)->first();

        return $profile === null || $groups === [] ? [] : $this->billing->costs($profile, $groups);
    }

    private function find(Request $request, Organization $organization, string $id): AutoscaleGroup
    {
        $found = AutoscaleGroup::query()->with(['region', 'network', 'publicIp', 'loadBalancer', 'size', 'image'])->where('organization_id', $organization->id)->whereKey($id)->first()
            ?? throw new NotFoundHttpException;
        ProjectScope::check($request, $organization, $found->project_id);

        return $found;
    }

    private function authorize(Request $request, Organization $organization, Permission $permission): void
    {
        if (! Membership::of($request, $organization)->can($permission)) {
            throw new AccessDeniedHttpException('Your role in this organization cannot do that.');
        }
    }

    private function user(Request $request): User
    {
        $user = $request->user();

        return $user instanceof User ? $user : throw new \LogicException('Route requires a signed-in user.');
    }
}
