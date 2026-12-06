<?php

declare(strict_types=1);

namespace Modules\Compute\Http\Controllers;

use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Modules\Billing\Application\Prices;
use Modules\Billing\Domain\BillingProfile;
use Modules\Catalog\Domain\BillingCycle;
use Modules\Catalog\Domain\Image;
use Modules\Catalog\Domain\Size;
use Modules\Compute\Application\AutoscaleBilling;
use Modules\Compute\Application\AutoscaleGroups;
use Modules\Compute\Domain\AutoscaleGroup;
use Modules\Compute\Http\AutoscaleGroupJson;
use Modules\Compute\Http\Requests\AutoscaleGroupRequest;
use Modules\Infrastructure\Contracts\ProviderError;
use Modules\Network\Application\LoadBalancers;
use Modules\Network\Domain\Network;
use Modules\Network\Domain\NetworkStatus;
use Modules\Network\Domain\PublicIp;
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

    /** What a group can be made with: ready networks and their free IPs, fixed plans (hourly, per machine), images. */
    public function options(Request $request, Organization $organization): JsonResponse
    {
        $this->authorize($request, $organization, Permission::ViewResources);
        $scope = Membership::of($request, $organization)->projectIds();
        $networks = ! LoadBalancers::offered() ? collect() : Network::query()->with('region')->where('organization_id', $organization->id)->where('status', NetworkStatus::Implemented)
            ->whereIn('kind', ['isolated', 'vpc_tier'])->when($scope !== null, fn ($q) => $q->whereIn('project_id', $scope))->orderBy('name')->limit(200)->get();
        $ips = PublicIp::query()->whereIn('network_id', $networks->pluck('id'))->where('status', 'ready')->get()->filter(fn (PublicIp $ip): bool => $ip->takesRules())->groupBy('network_id');
        $regionIds = $networks->pluck('region_id')->unique()->values();
        $plans = Size::query()->offered()->where('is_custom', false)->orderBy('cpu')->orderBy('memory_mb')->get()
            ->map(static fn (Size $s): array => ['size' => $s, 'regions' => $regionIds->filter(fn (string $r): bool => ($o = $s->offeringIn($r)) !== null && ! $o->isCustom())->values()->all()])
            ->filter(static fn (array $p): bool => $p['regions'] !== []);
        $images = Image::query()->offered()->usableBy($organization->id)->whereNull('licence_extra_id')->orderBy('sort')->orderBy('name')->limit(300)->get()
            ->map(static fn (Image $i): array => ['image' => $i, 'regions' => $regionIds->filter(fn (string $r): bool => $i->offeringIn($r) !== null)->values()->all()])
            ->filter(static fn (array $i): bool => $i['regions'] !== []);

        // Each plan's hourly price per machine for this account (CloudBill's quote, one call).
        $references = [];
        foreach ($plans as $p) {
            if (($ref = $p['size']->reference(BillingCycle::hourly())) !== null) {
                $references[(string) $p['size']->id] = $ref;
            }
        }
        $profile = BillingProfile::query()->where('organization_id', $organization->id)->first();
        try {
            $prices = $profile === null || $references === [] ? [] : app(Prices::class)->quote($profile, $references);
        } catch (Throwable $e) {
            report($e);
            $prices = [];
        }

        return new JsonResponse(['data' => [
            'networks' => array_values($networks->map(static fn (Network $n): array => ['id' => $n->id, 'name' => $n->name, 'project_id' => $n->project_id,
                'region' => ['id' => $n->region_id, 'name' => $n->region->name],
                'public_ips' => array_values(($ips->get($n->id) ?? collect())->map(static fn (PublicIp $ip): array => ['id' => $ip->id, 'address' => $ip->address])->all())])->all()),
            'plans' => array_values($plans->map(static fn (array $p): array => ['id' => $p['size']->id, 'name' => $p['size']->name, 'cpu' => $p['size']->cpu,
                'memory_mb' => $p['size']->memory_mb, 'disk_gb' => $p['size']->disk_gb, 'region_ids' => $p['regions'],
                /** Per machine an hour for this account (null: not priced hourly). */
                'price_per_hour' => $prices[(string) $p['size']->id]['amount'] ?? null])->all()),
            'images' => array_values($images->map(static fn (array $i): array => ['id' => $i['image']->id, 'name' => $i['image']->name, 'os_family' => $i['image']->os_family,
                'min_disk_gb' => $i['image']->min_disk_gb, 'region_ids' => $i['regions']])->all()),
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
        $algorithm = $request->string('algorithm', 'roundrobin')->toString();
        $group = $this->groups->create($organization, $this->user($request), ['name' => $request->string('name')->toString(), 'project_id' => $project,
            'network_id' => $request->string('network_id')->toString(), 'public_ip_id' => $request->string('public_ip_id')->toString(),
            'public_port' => $request->integer('public_port'), 'private_port' => $request->integer('private_port'),
            'algorithm' => in_array($algorithm, ['leastconn', 'source'], true) ? $algorithm : 'roundrobin',
            'size_id' => $request->string('size_id')->toString(), 'image_id' => $request->string('image_id')->toString(),
            'ssh_key_id' => $request->filled('ssh_key_id') ? $request->string('ssh_key_id')->toString() : null,
            'boot_disk_gb' => $request->filled('boot_disk_gb') ? $request->integer('boot_disk_gb') : null,
            'min_members' => $request->integer('min_members'), 'max_members' => $request->integer('max_members'),
            'scale_up' => AutoscaleGroupRequest::rule($request, 'scale_up'), 'scale_down' => AutoscaleGroupRequest::rule($request, 'scale_down')]);

        return new JsonResponse(['data' => AutoscaleGroupJson::of($group->fresh() ?? $group)], 201);
    }

    public function show(Request $request, Organization $organization, string $group): JsonResponse
    {
        $this->authorize($request, $organization, Permission::ViewResources);

        $found = $this->find($request, $organization, $group);

        return new JsonResponse(['data' => AutoscaleGroupJson::of($found, true, $this->costs($organization, [$found])[$found->id] ?? null)]);
    }

    /** New bounds and rules. */
    public function update(Request $request, Organization $organization, string $group): JsonResponse
    {
        $this->authorize($request, $organization, Permission::ManageResources);
        $request->validate(AutoscaleGroupRequest::bounds());
        $found = $this->groups->update($this->find($request, $organization, $group), $request->integer('min_members'), $request->integer('max_members'),
            AutoscaleGroupRequest::rule($request, 'scale_up'), AutoscaleGroupRequest::rule($request, 'scale_down'));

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
