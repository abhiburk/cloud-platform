<?php

declare(strict_types=1);

namespace Modules\Network\Http\Controllers;

use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Modules\Billing\Application\Prices;
use Modules\Billing\Domain\BillingProfile;
use Modules\Network\Application\LoadBalancers;
use Modules\Network\Application\PublicIps;
use Modules\Network\Domain\FirewallRule;
use Modules\Network\Domain\LoadBalancer;
use Modules\Network\Domain\Network;
use Modules\Network\Domain\PortForwardingRule;
use Modules\Network\Domain\PublicIp;
use Modules\Network\Domain\Vpc;
use Modules\Network\Http\Requests\FirewallRuleRequest;
use Modules\Network\Http\Requests\LoadBalancerRequest;
use Modules\Network\Http\Requests\PortForwardingRuleRequest;
use Modules\Network\Http\Requests\StickinessRequest;
use Modules\Organizations\Domain\Organization;
use Modules\Organizations\Domain\Permission;
use Modules\Organizations\Http\Membership;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** A machine's public IP and the firewall rules letting traffic in (docs/NETWORKING.md, N2). */
final class PublicIpController
{
    public function __construct(private PublicIps $ips, private LoadBalancers $balancers) {}

    /** A network's public IPs: its machines' own and the extra ones acquired on it. */
    public function index(Request $request, Organization $organization, string $network): JsonResponse
    {
        $this->authorize($request, $organization, Permission::ViewResources);
        $found = $this->network($request, $organization, $network);
        $pending = $this->sourceNatRecords(collect([$found->loadMissing('region')]));
        $ips = PublicIp::query()->with('network.region')->where('network_id', $found->id)->where(fn ($q) => $q->whereIn('status', ['acquiring', 'ready', 'releasing'])
            ->orWhere(fn ($r) => $r->where('status', 'failed')->where('updated_at', '>', now()->subDay())))->orderByDesc('source_nat')->orderBy('created_at')->get();

        $rows = array_values($ips->map(fn (PublicIp $ip): array => self::json($ip->status === 'acquiring' || $ip->pending_operation !== null ? $this->ips->settle($ip) : $ip))->all());

        return new JsonResponse(['data' => [...self::sourceNat($pending), ...$rows]]);
    }

    /**
     * Makes sure each network's source NAT address is a public IP of its own; returns the networks whose address the
     * cloud couldn't name yet (shown as a plain row meanwhile).
     *
     * @param  Collection<int, Network>  $networks
     * @return Collection<int, Network>
     */
    private function sourceNatRecords(Collection $networks): Collection
    {
        return $networks->filter(function (Network $n): bool {
            try {
                return $this->ips->sourceNatOf($n) === null;
            } catch (\Throwable $exception) {
                report($exception);

                return true;
            }
        })->values();
    }

    /**
     * A network's source NAT address the cloud couldn't name yet, as a plain row (it becomes a public IP of its own).
     *
     * @param  Collection<int, Network>  $networks
     * @return list<array<string, mixed>>
     */
    private static function sourceNat(Collection $networks): array
    {
        return array_values($networks->filter(fn (Network $n): bool => $n->kind === 'isolated' && $n->source_nat_ip !== null && $n->status->value !== 'deleted')
            ->map(fn (Network $n): array => ['object' => 'public_ip', 'id' => "source-nat:{$n->id}", 'address' => $n->source_nat_ip, 'status' => 'ready', 'busy' => false, 'source_nat' => true,
                'failure_message' => null, 'virtual_machine_id' => null, 'network_id' => $n->id,
                'network' => ['id' => $n->id, 'name' => $n->name, 'region' => ['name' => $n->region->name, 'country_code' => $n->region->country_code]],
                'vpc' => null, 'virtual_machine' => null, 'created_at' => ($n->implemented_at ?? $n->created_at)->toIso8601ZuluString(), 'nat' => 'source', 'extra' => false, 'price' => null,
                'firewall_rules' => [], 'port_forwarding_rules' => [], 'load_balancers' => []])->all());
    }

    /** The organization's public IPs in use, across its networks (the Public IPs page); `project_id` narrows to one project. */
    public function all(Request $request, Organization $organization): JsonResponse
    {
        $this->authorize($request, $organization, Permission::ViewResources);
        $request->validate(['project_id' => ['nullable', 'uuid']]);
        $allowed = Membership::of($request, $organization)->projectIds();
        // Each isolated network's outbound address as a public IP of its own (listed below with the others).
        $networks = Network::query()->with('region')->where('organization_id', $organization->id)->where('kind', 'isolated')->whereNotNull('source_nat_ip')->where('status', '!=', 'deleted')
            ->when($allowed !== null, fn ($n) => $n->whereIn('project_id', $allowed ?? []))
            ->when($request->filled('project_id'), fn ($n) => $n->where('project_id', $request->string('project_id')->toString()))->orderBy('created_at')->get();
        $pending = $this->sourceNatRecords($networks);
        $ips = PublicIp::query()->with('network.region')->where('organization_id', $organization->id)
            ->whereHas('network', fn ($q) => $q->when($allowed !== null, fn ($n) => $n->whereIn('project_id', $allowed ?? []))
                ->when($request->filled('project_id'), fn ($n) => $n->where('project_id', $request->string('project_id')->toString())))
            ->where(fn ($q) => $q->whereIn('status', ['acquiring', 'ready', 'releasing'])->orWhere(fn ($r) => $r->where('status', 'failed')->where('updated_at', '>', now()->subDay())))
            ->orderByDesc('source_nat')->orderBy('created_at')->get();

        $vpcs = Vpc::query()->with('region')->where('organization_id', $organization->id)->where('status', 'ready')->whereNotNull('source_nat_ip')
            ->when($allowed !== null, fn ($n) => $n->whereIn('project_id', $allowed ?? []))
            ->when($request->filled('project_id'), fn ($n) => $n->where('project_id', $request->string('project_id')->toString()))->orderBy('created_at')->get();

        return new JsonResponse(['data' => [...self::sourceNat($pending), ...self::vpcSourceNat($vpcs),
            ...array_values($ips->map(fn (PublicIp $ip): array => self::json($ip->status === 'acquiring' || $ip->pending_operation !== null ? $this->ips->settle($ip) : $ip))->all())]]);
    }

    /** A VPC's public IPs: its source NAT address, then the IPs acquired for its tiers. */
    public function ofVpc(Request $request, Organization $organization, string $vpc): JsonResponse
    {
        $this->authorize($request, $organization, Permission::ViewResources);
        $found = Vpc::query()->with('region')->where('organization_id', $organization->id)->find($vpc) ?? throw new NotFoundHttpException;
        $allowed = Membership::of($request, $organization)->projectIds();
        if ($allowed !== null && ! in_array($found->project_id, $allowed, true)) {
            throw new NotFoundHttpException;
        }
        $ips = PublicIp::query()->with(['network.region', 'network.vpc'])->whereIn('network_id', Network::query()->where('vpc_id', $found->id)->select('id'))
            ->where(fn ($q) => $q->whereIn('status', ['acquiring', 'ready', 'releasing'])->orWhere(fn ($r) => $r->where('status', 'failed')->where('updated_at', '>', now()->subDay())))
            ->orderByDesc('source_nat')->orderBy('created_at')->get();

        return new JsonResponse(['data' => [...self::vpcSourceNat(collect([$found])), ...array_values($ips->map(fn (PublicIp $ip): array => self::json($ip->status === 'acquiring' || $ip->pending_operation !== null ? $this->ips->settle($ip) : $ip))->all())]]);
    }

    /**
     * VPCs' source NAT addresses (their router's outbound IP), listed with the IPs.
     *
     * @param  Collection<int, Vpc>  $vpcs
     * @return list<array<string, mixed>>
     */
    private static function vpcSourceNat(Collection $vpcs): array
    {
        return array_values($vpcs->filter(fn (Vpc $v): bool => $v->source_nat_ip !== null && $v->status->value === 'ready')
            ->map(fn (Vpc $v): array => ['object' => 'public_ip', 'id' => "source-nat:{$v->id}", 'address' => $v->source_nat_ip, 'status' => 'ready', 'busy' => false,
                'source_nat' => true, 'failure_message' => null, 'virtual_machine_id' => null, 'network_id' => null,
                'network' => ['id' => $v->id, 'name' => $v->name, 'region' => ['name' => $v->region->name, 'country_code' => $v->region->country_code]], 'vpc' => ['id' => $v->id, 'name' => $v->name],
                'virtual_machine' => null, 'created_at' => ($v->ready_at ?? $v->created_at)->toIso8601ZuluString(), 'nat' => 'source', 'extra' => false, 'price' => null,
                'firewall_rules' => [], 'port_forwarding_rules' => [], 'load_balancers' => []])->all());
    }

    /** Turn on static NAT: every port of this extra IP goes to one machine of its network (firewall rules only after). */
    public function enableStaticNat(Request $request, Organization $organization, string $publicIp): JsonResponse
    {
        $this->authorize($request, $organization, Permission::ManageResources);
        $request->validate(['virtual_machine_id' => ['required', 'uuid']]);

        return new JsonResponse(['data' => self::json($this->ips->enableStaticNat($this->find($request, $organization, $publicIp), $request->string('virtual_machine_id')->toString()))]);
    }

    /** Turn off static NAT: the IP stays, for port forwarding and load balancing. */
    public function disableStaticNat(Request $request, Organization $organization, string $publicIp): JsonResponse
    {
        $this->authorize($request, $organization, Permission::ManageResources);

        return new JsonResponse(['data' => self::json($this->ips->disableStaticNat($this->find($request, $organization, $publicIp)))]);
    }

    /** Acquire an extra public IP on the network: billed per IP from now until released, used for port forwarding. */
    public function store(Request $request, Organization $organization, string $network): JsonResponse
    {
        $this->authorize($request, $organization, Permission::ManageResources);
        $user = $request->user() instanceof User ? $request->user() : throw new AccessDeniedHttpException;

        return new JsonResponse(['data' => self::json($this->ips->acquire($organization, $user, $this->network($request, $organization, $network)))], 201);
    }

    /** Release an extra public IP: its rules go with it, its charges stop. */
    public function destroy(Request $request, Organization $organization, string $publicIp): JsonResponse
    {
        $this->authorize($request, $organization, Permission::ManageResources);

        return new JsonResponse(['data' => self::json($this->ips->release($this->find($request, $organization, $publicIp)))]);
    }

    /** Forward public ports of an extra IP to a machine of its network. */
    public function storeForward(PortForwardingRuleRequest $request, Organization $organization, string $publicIp): JsonResponse
    {
        $this->authorize($request, $organization, Permission::ManageResources);
        $user = $request->user();
        $rule = $this->ips->addForward($this->find($request, $organization, $publicIp), $request->rule(), $user instanceof User ? $user->id : null);

        return new JsonResponse(['data' => self::forward($rule)], 201);
    }

    /** Points a rule at another machine or private ports; its public ports stay. */
    public function updateForward(Request $request, Organization $organization, string $portForwardingRule): JsonResponse
    {
        $this->authorize($request, $organization, Permission::ManageResources);
        $request->validate(['virtual_machine_id' => ['required', 'uuid'], 'private_start' => ['required', 'integer', 'between:1,65535']]);
        $rule = PortForwardingRule::query()->with('publicIp.network')->where('organization_id', $organization->id)->find($portForwardingRule) ?? throw new NotFoundHttpException;
        $this->find($request, $organization, $rule->public_ip_id);

        return new JsonResponse(['data' => self::forward($this->ips->updateForward($rule, $request->string('virtual_machine_id')->toString(), $request->integer('private_start')))]);
    }

    public function destroyForward(Request $request, Organization $organization, string $portForwardingRule): JsonResponse
    {
        $this->authorize($request, $organization, Permission::ManageResources);
        $rule = PortForwardingRule::query()->where('organization_id', $organization->id)->find($portForwardingRule) ?? throw new NotFoundHttpException;
        $this->find($request, $organization, $rule->public_ip_id);

        return new JsonResponse(['data' => self::forward($this->ips->deleteForward($rule))]);
    }

    /** Share a public port of an extra IP between machines of its network. */
    public function storeBalancer(LoadBalancerRequest $request, Organization $organization, string $publicIp): JsonResponse
    {
        $this->authorize($request, $organization, Permission::ManageResources);
        $user = $request->user();
        $lb = $this->balancers->create($this->find($request, $organization, $publicIp), $request->balancer(), $user instanceof User ? $user->id : null);

        return new JsonResponse(['data' => self::balancer($lb)], 201);
    }

    public function destroyBalancer(Request $request, Organization $organization, string $loadBalancer): JsonResponse
    {
        $this->authorize($request, $organization, Permission::ManageResources);

        return new JsonResponse(['data' => self::balancer($this->balancers->delete($this->findBalancer($request, $organization, $loadBalancer)))]);
    }

    /** Put a machine of the IP's network behind the load balancer. */
    public function addBalancedMachine(Request $request, Organization $organization, string $loadBalancer): JsonResponse
    {
        $this->authorize($request, $organization, Permission::ManageResources);
        $request->validate(['virtual_machine_id' => ['required', 'uuid']]);
        $lb = $this->findBalancer($request, $organization, $loadBalancer);
        $this->balancers->addMachine($lb, $request->string('virtual_machine_id')->toString());

        return new JsonResponse(['data' => self::balancer($lb->refresh())], 201);
    }

    public function removeBalancedMachine(Request $request, Organization $organization, string $loadBalancer, string $virtualMachine): JsonResponse
    {
        $this->authorize($request, $organization, Permission::ManageResources);
        $lb = $this->findBalancer($request, $organization, $loadBalancer);
        $this->balancers->removeMachine($lb, $virtualMachine);

        return new JsonResponse(['data' => self::balancer($lb->refresh())]);
    }

    /** The public IP: its address, the machine it points at, and its firewall rules. */
    public function show(Request $request, Organization $organization, string $publicIp): JsonResponse
    {
        $this->authorize($request, $organization, Permission::ViewResources);

        $ip = $this->ips->settle($this->find($request, $organization, $publicIp));
        foreach ($ip->loadBalancers()->with('publicIp.network')->whereNotIn('status', ['deleted', 'failed'])->get() as $lb) {
            $this->balancers->settle($lb);
        }
        // What a new load balancer costs this customer (the New load balancer summary); null with billed false: free.
        $price = LoadBalancers::price();
        $profile = $price === null ? null : BillingProfile::query()->where('organization_id', $organization->id)->first();
        $quote = null;
        if ($price !== null && $profile !== null) {
            try {
                $quote = app(Prices::class)->quote($profile, ['lb' => $price])['lb'] ?? null;
            } catch (\Throwable $exception) {
                report($exception);
            }
        }

        return new JsonResponse(['data' => [...self::json($ip), 'load_balancers_offered' => LoadBalancers::offered(), 'load_balancers_billed' => $price !== null, 'load_balancer_price' => $quote]]);
    }

    /** Let inbound traffic through: TCP/UDP ports or ICMP, from some ranges (anywhere when left out). */
    public function storeRule(FirewallRuleRequest $request, Organization $organization, string $publicIp): JsonResponse
    {
        $this->authorize($request, $organization, Permission::ManageResources);
        $user = $request->user();
        $rule = $this->ips->addRule($this->find($request, $organization, $publicIp), $request->rule(), $user instanceof User ? $user->id : null);

        return new JsonResponse(['data' => self::rule($rule)], 201);
    }

    public function destroyRule(Request $request, Organization $organization, string $firewallRule): JsonResponse
    {
        $this->authorize($request, $organization, Permission::ManageResources);
        $rule = FirewallRule::query()->where('organization_id', $organization->id)->find($firewallRule) ?? throw new NotFoundHttpException;
        $this->find($request, $organization, $rule->public_ip_id);   // the member may see its machine

        return new JsonResponse(['data' => self::rule($this->ips->deleteRule($rule))]);
    }

    /** @return array<string, mixed> */
    private static function json(PublicIp $ip): array
    {
        $ip->loadMissing(['network.region', 'network.vpc']);

        return ['object' => 'public_ip', 'id' => $ip->id, 'address' => $ip->address, 'status' => $ip->status, 'busy' => $ip->pending_operation !== null || $ip->status === 'acquiring', 'source_nat' => $ip->source_nat,
            'failure_message' => $ip->failure_message, 'virtual_machine_id' => $ip->machine_id, 'network_id' => $ip->network_id,
            'network' => ['id' => $ip->network->id, 'name' => $ip->network->name, 'region' => ['name' => $ip->network->region->name, 'country_code' => $ip->network->region->country_code]],
            /** The VPC whose tier the IP serves (network ACLs instead of a firewall); null on an isolated network. */
            'vpc' => $ip->network->vpc === null ? null : ['id' => $ip->network->vpc->id, 'name' => $ip->network->vpc->name],
            'virtual_machine' => $ip->machine_id === null ? null : ['id' => $ip->machine_id, 'name' => DB::table('machines')->where('id', $ip->machine_id)->value('name')],
            'created_at' => $ip->created_at->toIso8601ZuluString(),
            /** extra: acquired by hand, billed per IP; otherwise a machine's own (static NAT), billed with it */
            /** static: all its ports go to virtual_machine (firewall rules only); null: an extra IP for port forwarding and load balancing */
            'nat' => $ip->source_nat ? 'source' : ($ip->machine_id !== null ? 'static' : null),
            'extra' => $ip->isExtra(), 'price' => $ip->price_reference === null ? null : ['offering' => $ip->price_reference['offering'], 'billing_cycle' => $ip->price_reference['billing_cycle']],
            'firewall_rules' => array_values($ip->firewallRules()->where('status', '!=', 'deleted')->orderBy('created_at')->get()->map(self::rule(...))->all()),
            'port_forwarding_rules' => array_values($ip->portForwardingRules()->where('status', '!=', 'deleted')->orderBy('public_start')->get()->map(self::forward(...))->all()),
            'load_balancers' => array_values($ip->loadBalancers()->where('status', '!=', 'deleted')->orderBy('public_port')->get()->map(self::balancer(...))->all())];
    }

    /** Configure the balancer's sticky sessions (or turn them off with method none). */
    /** Renames a load balancer and sets its algorithm; its ports stay as made. */
    public function updateBalancer(Request $request, Organization $organization, string $loadBalancer): JsonResponse
    {
        $this->authorize($request, $organization, Permission::ManageResources);
        $request->validate([
            'name' => ['required', 'string', 'max:63', 'regex:/^[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?$/D'],
            'algorithm' => ['required', 'in:roundrobin,leastconn,source'],
        ], ['name.regex' => 'Use lowercase letters, numbers and hyphens (not at the start or end), like web-lb.',
        ]);
        /** @var 'roundrobin'|'leastconn'|'source' $algorithm */
        $algorithm = $request->string('algorithm')->toString();
        $lb = $this->balancers->update($this->findBalancer($request, $organization, $loadBalancer), $request->string('name')->toString(), $algorithm);

        return new JsonResponse(['data' => self::balancer($lb)]);
    }

    public function stickiness(StickinessRequest $request, Organization $organization, string $loadBalancer): JsonResponse
    {
        $this->authorize($request, $organization, Permission::ManageResources);
        $lb = $this->findBalancer($request, $organization, $loadBalancer);

        return new JsonResponse(['data' => self::balancer($this->balancers->configureStickiness($lb, $request->policy()))]);
    }

    /** @return array<string, mixed> */
    private static function balancer(LoadBalancer $lb): array
    {
        $members = $lb->members()->whereNotIn('load_balancer_members.status', ['removed'])->join('machines', 'machines.id', '=', 'load_balancer_members.machine_id')
            ->get(['load_balancer_members.*', 'machines.name as machine_name', 'machines.private_ip as machine_private_ip']);

        return ['object' => 'load_balancer', 'id' => $lb->id, 'name' => $lb->name, 'algorithm' => $lb->algorithm, 'protocol' => $lb->protocol, 'public_port' => $lb->public_port,
            'private_port' => $lb->private_port, 'status' => $lb->status, 'busy' => $lb->provider_job_id !== null || $lb->stickiness_job_id !== null || $members->contains(fn ($m) => in_array($m->status, ['waiting', 'adding', 'removing'], true)),
            'failure_message' => $lb->failure_message,
            /** method LbCookie|AppCookie|SourceBased with its params; status applying|active|removing; null: no stickiness */
            'stickiness' => $lb->stickiness === null && $lb->stickiness_status === null ? null : ['method' => $lb->stickiness['method'] ?? null, 'params' => $lb->stickiness['params'] ?? [],
                'status' => $lb->stickiness_status, 'busy' => $lb->stickiness_job_id !== null],
            'stickiness_failure' => $lb->stickiness_failure,
            'machines' => array_values($members->map(fn ($m): array => ['id' => $m->machine_id, 'name' => $m->getAttribute('machine_name'), 'private_ip' => $m->getAttribute('machine_private_ip'),
                'status' => $m->status, 'failure_message' => $m->failure_message])->all())];
    }

    /** @return array<string, mixed> */
    private static function forward(PortForwardingRule $r): array
    {
        $machine = DB::table('machines')->where('id', $r->machine_id)->first(['name', 'private_ip']);

        return ['object' => 'port_forwarding_rule', 'id' => $r->id, 'protocol' => $r->protocol, 'public_start' => $r->public_start, 'public_end' => $r->public_end,
            'private_start' => $r->private_start, 'private_end' => $r->private_end, 'virtual_machine' => ['id' => $r->machine_id, 'name' => $machine?->name, 'private_ip' => $machine?->private_ip],
            'status' => $r->status, 'busy' => in_array($r->status, ['adding', 'deleting'], true), 'failure_message' => $r->failure_message];
    }

    /** @return array<string, mixed> */
    private static function rule(FirewallRule $r): array
    {
        return ['object' => 'firewall_rule', 'id' => $r->id, 'protocol' => $r->protocol, 'start_port' => $r->start_port, 'end_port' => $r->end_port, 'cidrs' => $r->cidrs,
            'status' => $r->status, 'busy' => in_array($r->status, ['adding', 'deleting'], true), 'failure_message' => $r->failure_message, 'created_at' => $r->created_at->toIso8601ZuluString()];
    }

    private function find(Request $request, Organization $organization, string $id): PublicIp
    {
        $ip = PublicIp::query()->with('network.region')->where('organization_id', $organization->id)->find($id) ?? throw new NotFoundHttpException;
        $allowed = Membership::of($request, $organization)->projectIds();
        if ($allowed !== null && ! in_array($ip->network->project_id, $allowed, true)) {
            throw new NotFoundHttpException;
        }

        return $ip;
    }

    private function findBalancer(Request $request, Organization $organization, string $id): LoadBalancer
    {
        $lb = LoadBalancer::query()->with('publicIp.network')->where('organization_id', $organization->id)->find($id) ?? throw new NotFoundHttpException;
        $this->find($request, $organization, $lb->public_ip_id);

        return $lb;
    }

    private function network(Request $request, Organization $organization, string $id): Network
    {
        $network = Network::query()->where('organization_id', $organization->id)->where('status', '!=', 'deleted')->find($id) ?? throw new NotFoundHttpException;
        $allowed = Membership::of($request, $organization)->projectIds();
        if ($allowed !== null && ! in_array($network->project_id, $allowed, true)) {
            throw new NotFoundHttpException;
        }

        return $network;
    }

    private function authorize(Request $request, Organization $organization, Permission $permission): void
    {
        if (! Membership::of($request, $organization)->can($permission)) {
            throw new AccessDeniedHttpException('Your role in this organization cannot do that.');
        }
    }
}
