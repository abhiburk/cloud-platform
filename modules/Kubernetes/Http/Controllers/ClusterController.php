<?php

declare(strict_types=1);

namespace Modules\Kubernetes\Http\Controllers;

use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\ValidationException;
use Modules\Billing\Application\Ordering;
use Modules\Billing\Application\Prices;
use Modules\Billing\Domain\BillingProfile;
use Modules\Catalog\Domain\BillingCycle;
use Modules\Catalog\Domain\CloudService;
use Modules\Catalog\Domain\Region;
use Modules\Catalog\Domain\Size;
use Modules\Infrastructure\Application\Connections;
use Modules\Infrastructure\Contracts\ProviderError;
use Modules\Kubernetes\Application\Clusters;
use Modules\Kubernetes\Application\ClusterScaling;
use Modules\Kubernetes\Application\ClusterSync;
use Modules\Kubernetes\Application\KubernetesBilling;
use Modules\Kubernetes\Domain\ClusterStatus;
use Modules\Kubernetes\Domain\KubernetesCluster;
use Modules\Kubernetes\Domain\KubernetesClusterEvent;
use Modules\Kubernetes\Domain\KubernetesVersion;
use Modules\Kubernetes\Http\ClusterJson;
use Modules\Kubernetes\Http\Requests\ClusterRequest;
use Modules\Organizations\Application\Projects;
use Modules\Organizations\Domain\Organization;
use Modules\Organizations\Domain\Permission;
use Modules\Organizations\Http\Membership;
use Modules\Organizations\Http\ProjectScope;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Throwable;

/** Kubernetes clusters (docs/KUBERNETES.md): list, create options, create, show, start, stop, delete, kubeconfig. */
final readonly class ClusterController
{
    public function __construct(private Clusters $clusters, private ClusterSync $sync) {}

    public function index(Request $request, Organization $organization): JsonResponse
    {
        $this->authorize($request, $organization, Permission::ViewResources);
        $scope = Membership::of($request, $organization)->projectIds();
        $list = KubernetesCluster::query()->with(['region', 'version', 'size'])->where('organization_id', $organization->id)
            ->when($scope !== null, fn ($q) => $q->whereIn('project_id', $scope))
            // shortcut: not paginated (3 clusters per tier by default; at most 200 shown), page it like machines if limits grow past that.
            ->where(fn ($q) => $q->whereNotIn('status', ['deleted', 'failed'])->orWhere('updated_at', '>', now()->subDays(7)))->latest()->limit(200)->get()
            ->map(fn (KubernetesCluster $c): KubernetesCluster => $c->status->busy() ? $this->sync->refresh($c) : $c);

        $costs = $this->costs($organization, array_values($list->all()));

        return new JsonResponse(['data' => array_values($list->map(static fn (KubernetesCluster $c): array => [...ClusterJson::of($c), 'cost' => $costs[$c->id] ?? null])->all())]);
    }

    /** What a new cluster can be made with: per offered region, its offered versions and the plans meeting their minimum. */
    public function options(Request $request, Organization $organization, Connections $connections): JsonResponse
    {
        $this->authorize($request, $organization, Permission::ViewResources);
        $regions = [];
        if (CloudService::offered('kubernetes')) {
            foreach (Region::query()->offered()->orderBy('sort')->get() as $region) {
                try {
                    $connection = $connections->connectionId($region->id, 'kubernetes');
                } catch (Throwable) {
                    continue;
                }
                $versions = KubernetesVersion::query()->offered()->where('connection_id', $connection)
                    ->where(fn ($q) => $q->whereNull('provider_zone_id')->orWhere('provider_zone_id', $region->provider_zone_id))->orderByDesc('semantic_version')->get();
                if ($versions->isEmpty()) {
                    continue;
                }
                $minCpu = (int) $versions->min('min_cpu');
                $minMemory = (int) $versions->min('min_memory_mb');
                $plans = Size::query()->offered()->where('is_custom', false)->where('cpu', '>=', $minCpu)->where('memory_mb', '>=', $minMemory)->orderBy('cpu')->orderBy('memory_mb')->get()
                    // CloudStack's Kubernetes service needs a fixed compute offering for the nodes, not a custom one.
                    ->filter(fn (Size $s): bool => ($o = $s->offeringIn($region->id)) !== null && ! $o->isCustom());
                $regions[] = ['id' => $region->id, 'name' => $region->name, 'country_code' => $region->country_code,
                    'versions' => array_values($versions->map(static fn (KubernetesVersion $v): array => ['id' => $v->id, 'name' => $v->name, 'min_cpu' => $v->min_cpu,
                        'min_memory_mb' => $v->min_memory_mb, 'supports_ha' => $v->supports_ha, 'supports_autoscaling' => $v->supports_autoscaling])->all()),
                    'plans' => array_values($plans->map(static fn (Size $s): array => ['id' => $s->id, 'name' => $s->name, 'cpu' => $s->cpu, 'memory_mb' => $s->memory_mb, 'disk_gb' => $s->disk_gb])->all())];
                $allPlans[] = $plans;
            }
        }

        // Each plan's hourly price per node for this account (CloudBill's quote, one call), as sizes show theirs.
        $profile = BillingProfile::query()->where('organization_id', $organization->id)->first();
        $references = [];
        foreach ($allPlans ?? [] as $plans) {
            foreach ($plans as $size) {
                if (($ref = $size->reference(BillingCycle::hourly())) !== null) {
                    $references[(string) $size->id] = $ref;
                }
            }
        }
        try {
            $prices = $profile === null || $references === [] ? [] : app(Prices::class)->quote($profile, $references);
        } catch (Throwable $e) {
            report($e);
            $prices = [];
        }
        foreach ($regions as $i => $region) {
            foreach ($region['plans'] as $j => $plan) {
                /** CloudBill's price per node an hour, before tax; null: not priced for this account. */
                $regions[$i]['plans'][$j]['price_per_hour'] = $prices[$plan['id']]['amount'] ?? null;
            }
        }

        return new JsonResponse(['data' => ['regions' => $regions, 'max_workers' => Clusters::MAX_WORKERS]]);
    }

    /** What a cluster would cost, hourly: per hour and about a month (730 h), the fee, nodes, their disks and the IP together. */
    public function estimate(Request $request, Organization $organization, KubernetesBilling $billing, Ordering $ordering): JsonResponse
    {
        $this->authorize($request, $organization, Permission::ViewResources);
        $request->validate(['region_id' => ['required', 'uuid'], 'size_id' => ['required', 'uuid'], 'workers' => ['required', 'integer', 'between:1,50'], 'ha' => ['sometimes', 'boolean'],
            'node_disk_gb' => ['nullable', 'integer', 'between:10,500']]);
        $size = Size::query()->offered()->find($request->string('size_id')->toString()) ?? throw new NotFoundHttpException;
        $region = Region::query()->offered()->find($request->string('region_id')->toString()) ?? throw new NotFoundHttpException;
        $profile = BillingProfile::for($organization);
        $diskGb = $size->disk_gb > 0 ? 0 : ($request->filled('node_disk_gb') ? $request->integer('node_disk_gb') : KubernetesBilling::DEFAULT_NODE_DISK_GB);
        $nodes = ($request->boolean('ha') ? 3 : 1) + $request->integer('workers');
        $month = $ordering->total($profile, KubernetesBilling::parts($billing->prices($profile, $size, $region->id, $diskGb), $nodes, $diskGb));

        return new JsonResponse(['data' => ['currency' => $month['currency'], 'per_month' => $month['amount'], 'per_hour' => bcdiv($month['amount'], '730', 4), 'nodes' => $nodes,
            'node_disk_gb' => $size->disk_gb > 0 ? $size->disk_gb : $diskGb]]);
    }

    /** Creates a cluster (only while CloudBill says the account is ready: `billing.ready`). */
    public function store(ClusterRequest $request, Organization $organization): JsonResponse
    {
        $this->authorize($request, $organization, Permission::ManageResources);
        $project = app(Projects::class)->resolve($organization, $request->filled('project_id') ? $request->string('project_id')->toString() : null, Membership::of($request, $organization))->id;
        $int = static fn (string $key): ?int => $request->filled($key) ? $request->integer($key) : null;
        $cluster = $this->clusters->create($organization, $this->user($request), ['name' => $request->string('name')->toString(), 'region_id' => $request->string('region_id')->toString(),
            'kubernetes_version_id' => $request->string('kubernetes_version_id')->toString(), 'size_id' => $request->string('size_id')->toString(), 'workers' => $request->integer('workers'),
            'ha' => $request->boolean('ha'), 'autoscaling' => $request->boolean('autoscaling'), 'min_workers' => $int('min_workers'), 'max_workers' => $int('max_workers'),
            'ssh_key_id' => $request->filled('ssh_key_id') ? $request->string('ssh_key_id')->toString() : null, 'node_disk_gb' => $int('node_disk_gb'), 'project_id' => $project]);

        return new JsonResponse(['data' => ClusterJson::of($cluster->load(['region', 'version', 'size']), true)], 201);
    }

    public function show(Request $request, Organization $organization, string $cluster): JsonResponse
    {
        $this->authorize($request, $organization, Permission::ViewResources);

        $found = $this->sync->refresh($this->find($request, $organization, $cluster))->load(['region', 'version', 'size']);
        $upgrades = $found->status === ClusterStatus::Deleted ? [] : app(ClusterScaling::class)->upgrades($found);

        return new JsonResponse(['data' => [...ClusterJson::of($found, true),
            /** At its current size, from the prices it is billed at: each part's hourly rate, per hour and month, and the autoscaling range. */
            'cost' => $this->costs($organization, [$found])[$found->id] ?? null,
            /** Newer versions it can be upgraded to. */
            'upgrades' => array_map(static fn (KubernetesVersion $v): array => ['id' => $v->id, 'name' => $v->name], $upgrades)]]);
    }

    public function act(Request $request, Organization $organization, string $cluster, string $action): JsonResponse
    {
        $this->authorize($request, $organization, Permission::ManageResources);
        $found = $this->clusters->act($this->find($request, $organization, $cluster), $action, $this->user($request));

        return new JsonResponse(['data' => ClusterJson::of($found->load(['region', 'version', 'size']), true)], 202);
    }

    public function destroy(Request $request, Organization $organization, string $cluster): JsonResponse
    {
        $this->authorize($request, $organization, Permission::ManageResources);
        $found = $this->find($request, $organization, $cluster);
        if ($request->input('confirm_name') !== $found->name) {
            throw ValidationException::withMessages(['confirm_name' => "Type the cluster's name, {$found->name}, to confirm."]);
        }

        return new JsonResponse(['data' => ClusterJson::of($this->clusters->act($found, 'delete', $this->user($request))->load(['region', 'version', 'size']), true)], 202);
    }

    public function scale(Request $request, Organization $organization, string $cluster, ClusterScaling $scaling): JsonResponse
    {
        $this->authorize($request, $organization, Permission::ManageResources);
        $request->validate(['workers' => ['nullable', 'integer', 'between:1,50'], 'size_id' => ['nullable', 'uuid'], 'remove_node_ids' => ['sometimes', 'array', 'max:50'], 'remove_node_ids.*' => ['uuid']]);
        $found = $scaling->scale($this->find($request, $organization, $cluster), $request->filled('workers') ? $request->integer('workers') : null,
            $request->filled('size_id') ? $request->string('size_id')->toString() : null, array_values(array_map('strval', (array) $request->input('remove_node_ids', []))), $this->user($request));

        return new JsonResponse(['data' => ClusterJson::of($found->load(['region', 'version', 'size']), true)], 202);
    }

    public function autoscale(Request $request, Organization $organization, string $cluster, ClusterScaling $scaling): JsonResponse
    {
        $this->authorize($request, $organization, Permission::ManageResources);
        $request->validate(['enabled' => ['required', 'boolean'], 'min_workers' => ['nullable', 'required_if:enabled,true', 'integer', 'between:1,50'],
            'max_workers' => ['nullable', 'required_if:enabled,true', 'integer', 'between:1,50']]);
        $found = $scaling->autoscale($this->find($request, $organization, $cluster), $request->boolean('enabled'), $request->filled('min_workers') ? $request->integer('min_workers') : null,
            $request->filled('max_workers') ? $request->integer('max_workers') : null, $this->user($request));

        return new JsonResponse(['data' => ClusterJson::of($found->load(['region', 'version', 'size']), true)], 202);
    }

    public function upgrade(Request $request, Organization $organization, string $cluster, ClusterScaling $scaling): JsonResponse
    {
        $this->authorize($request, $organization, Permission::ManageResources);
        $request->validate(['kubernetes_version_id' => ['required', 'uuid']]);
        $found = $scaling->upgrade($this->find($request, $organization, $cluster), $request->string('kubernetes_version_id')->toString(), $this->user($request));

        return new JsonResponse(['data' => ClusterJson::of($found->load(['region', 'version', 'size']), true)], 202);
    }

    /** The rules CloudStack keeps on the cluster's public IP (firewall, port forwarding, load balancing), read only. */
    public function rules(Request $request, Organization $organization, string $cluster): JsonResponse
    {
        $this->authorize($request, $organization, Permission::ViewResources);
        $found = $this->find($request, $organization, $cluster);
        $empty = ['firewall' => [], 'port_forwarding' => [], 'load_balancing' => []];
        if ($found->provider_public_ip_id === null || $found->status === ClusterStatus::Deleted) {
            return new JsonResponse(['data' => $empty]);
        }
        $rules = $this->sync->cloud($found)->publicIpRules($found->provider_public_ip_id);
        $names = $found->allNodes()->pluck('name', 'provider_vm_id')->all();
        foreach ($rules['port_forwarding'] as $i => $rule) {
            $rules['port_forwarding'][$i]['virtual_machine_name'] = $names[$rule['virtual_machine_id']] ?? $rule['virtual_machine_name'];
            unset($rules['port_forwarding'][$i]['virtual_machine_id']);
        }
        foreach ($rules['load_balancing'] as $i => $rule) {
            $rules['load_balancing'][$i]['nodes'] = array_map(static fn (string $id): string => (string) ($names[$id] ?? $id), $rule['virtual_machine_ids']);
            unset($rules['load_balancing'][$i]['virtual_machine_ids']);
        }

        return new JsonResponse(['data' => [...$rules, 'public_ip' => $found->public_ip]]);
    }

    /**
     * A node's console in the browser (CloudStack's console proxy): a short-lived URL, made at each request, recorded in
     * the cluster's activity. For when SSH doesn't answer. Nodes are managed with the cluster, not as machines.
     */
    public function console(Request $request, Organization $organization, string $cluster, string $node): JsonResponse
    {
        $this->authorize($request, $organization, Permission::ManageResources);
        $found = $this->find($request, $organization, $cluster);
        $vm = $found->nodes()->whereKey($node)->first() ?? throw new NotFoundHttpException;
        if ($found->status !== ClusterStatus::Running || $vm->state !== 'Running') {
            throw new ConflictHttpException('The console opens on a running node of a running cluster.');
        }
        try {
            $url = $this->sync->cloud($found)->consoleUrl($vm->provider_vm_id, $request->ip());
        } catch (ProviderError $error) {
            throw new ConflictHttpException($error->getMessage());
        }
        KubernetesClusterEvent::record($found, 'console', 'succeeded', $vm->name, $this->user($request)->id);

        return new JsonResponse(['data' => ['object' => 'node_console', 'url' => $url]]);
    }

    /** The cluster's kubeconfig, as a file. */
    public function kubeconfig(Request $request, Organization $organization, string $cluster): Response
    {
        $this->authorize($request, $organization, Permission::ManageResources);
        $found = $this->find($request, $organization, $cluster);
        $config = $found->provider_cluster_id === null || $found->status !== ClusterStatus::Running ? null : $this->sync->cloud($found)->kubernetesConfig($found->provider_cluster_id);
        if ($config === null) {
            throw new NotFoundHttpException('The kubeconfig is available once the cluster runs.');
        }

        return new Response($config, 200, ['Content-Type' => 'application/yaml', 'Content-Disposition' => "attachment; filename=\"{$found->name}.kubeconfig\""]);
    }

    /**
     * @param  list<KubernetesCluster>  $clusters
     * @return array<string, mixed> by cluster id; empty when CloudBill can't be asked (the page still shows)
     */
    private function costs(Organization $organization, array $clusters): array
    {
        $profile = BillingProfile::query()->where('organization_id', $organization->id)->first();
        if ($profile === null || $clusters === []) {
            return [];
        }
        try {
            return app(KubernetesBilling::class)->costs($profile, $clusters);
        } catch (Throwable $e) {
            report($e);

            return [];
        }
    }

    private function find(Request $request, Organization $organization, string $id): KubernetesCluster
    {
        $found = KubernetesCluster::query()->with(['region', 'version', 'size'])->where('organization_id', $organization->id)->whereKey($id)->first() ?? throw new NotFoundHttpException;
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
