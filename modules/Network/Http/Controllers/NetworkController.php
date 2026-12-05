<?php

declare(strict_types=1);

namespace Modules\Network\Http\Controllers;

use App\Http\FilteredPage;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Billing\Application\Commitments;
use Modules\Billing\Application\Coupons;
use Modules\Billing\Application\Ordering;
use Modules\Billing\Application\PriceReference;
use Modules\Billing\Application\Prices;
use Modules\Billing\Domain\BillingProfile;
use Modules\Catalog\Domain\BillingCycle;
use Modules\Catalog\Domain\NetworkOffering;
use Modules\Compute\Domain\Machine;
use Modules\Network\Application\EgressRules;
use Modules\Network\Application\NetworkEdits;
use Modules\Network\Application\Networks;
use Modules\Network\Domain\EgressRule;
use Modules\Network\Domain\Network;
use Modules\Network\Domain\Vpc;
use Modules\Network\Http\Requests\NetworkRequest;
use Modules\Organizations\Application\Projects;
use Modules\Organizations\Domain\Organization;
use Modules\Organizations\Domain\Permission;
use Modules\Organizations\Http\Membership;
use Modules\Organizations\Http\ProjectScope;
use Modules\Quotas\Application\Quotas;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Throwable;

/** Networks: any member sees them; creating and deleting needs `resources.manage`. */
final readonly class NetworkController
{
    public function __construct(private Networks $networks, private Prices $prices, private Ordering $ordering) {}

    /** The organization's networks (deleted ones for 7 days), with machines on each, and the limit in use. */
    public function index(Request $request, Organization $organization): JsonResponse
    {
        $this->authorize($request, $organization, Permission::ViewResources);
        $request->validate(['region_id' => ['nullable', 'uuid'], 'project_id' => ['nullable', 'uuid']]);
        $page = FilteredPage::of($request, Network::query()->where('organization_id', $organization->id)->when(Membership::of($request, $organization)->projectIds() !== null, fn ($q) => $q->whereIn('project_id', Membership::of($request, $organization)->projectIds() ?? []))->with(['region', 'offering', 'project'])
            ->when($request->filled('project_id'), fn ($q) => $q->where('project_id', $request->string('project_id')->toString()))
            ->when($request->filled('region_id'), fn ($q) => $q->where('region_id', $request->string('region_id')->toString()))
            ->where(fn ($q) => $q->where('status', '!=', 'deleted')->orWhere('updated_at', '>', now()->subDays(7)))->latest()->orderByDesc('id'), [
                'live' => fn ($q) => $q->whereIn('status', ['allocated', 'implemented']),
                'active' => fn ($q) => $q->where('status', 'implemented'),
                'unused' => fn ($q) => $q->where('status', 'allocated'),
                'gone' => fn ($q) => $q->where('status', 'deleted'),
            ]);
        $list = $page->items->map(fn (Network $n): Network => $n->status->isLive() ? $this->networks->refresh($n)->load(['region', 'offering']) : $n);
        $prices = $this->priced($organization, $list->values()->all());
        $machines = Machine::query()->whereIn('network_id', $list->modelKeys())->whereNotIn('status', ['destroyed', 'failed'])
            ->selectRaw('network_id, count(*) as n')->groupBy('network_id')->pluck('n', 'network_id');

        return new JsonResponse(['data' => array_values($list->map(fn (Network $n): array => self::json($n, $prices[$n->id] ?? null, (int) ($machines[$n->id] ?? 0)))->all()), 'meta' => $page->meta,
            'limits' => ['max_networks' => app(Quotas::class)->limit($organization->id, 'network.networks'),
                'networks' => Network::query()->where('organization_id', $organization->id)->whereIn('status', ['allocated', 'implemented', 'deleting'])->count()]]);
    }

    /** Creates a network (allocated: billed from its first machine). `billing.ready`. */
    public function store(NetworkRequest $request, Organization $organization): JsonResponse
    {
        $this->authorize($request, $organization, Permission::ManageResources);
        $user = $request->user();
        [$network, $coupon] = app(Coupons::class)->atCheckout(BillingProfile::for($organization), $request->input('coupon'),
            fn (): Network => $this->networks->create($organization, $user instanceof User ? $user : throw new \LogicException, [...$request->network(), 'project_id' => $this->project($request, $organization)]));
        $network->load(['region', 'offering']);

        return new JsonResponse(['data' => [...self::json($network, $this->priced($organization, [$network])[$network->id] ?? null, 0), 'coupon' => $coupon]], 201);
    }

    public function show(Request $request, Organization $organization, string $network): JsonResponse
    {
        $this->authorize($request, $organization, Permission::ViewResources);
        $found = $this->networks->refresh($this->find($organization, $network))->load(['region', 'offering']);
        $machines = Machine::query()->where('network_id', $found->id)->with(['image.operatingSystem', 'size'])->where(fn ($q) => $q->whereNotIn('status', ['destroyed', 'failed'])->orWhere('updated_at', '>', now()->subDays(7)))
            ->orderBy('name')->get();
        $live = $machines->filter(fn (Machine $m): bool => $m->status->isLive())->count();

        return new JsonResponse(['data' => [...self::json($found, $this->priced($organization, [$found])[$found->id] ?? null, $live),
            'machines' => array_values($machines->map(static fn (Machine $m): array => ['id' => $m->id, 'name' => $m->name, 'status' => $m->status->value, 'busy' => $m->status->isBusy(),
                'private_ip' => $m->private_ip, 'public_ip' => $m->public_ip, 'image' => $m->image->name, 'size' => "{$m->size->name} · {$m->size->cpu} vCPU"])->all())]]);
    }

    /** Changes its billing: now (prorated; unused prepaid time credited) or when its term ends; `paid_monthly` for a year paid monthly. */
    public function billing(Request $request, Organization $organization, string $network): JsonResponse
    {
        $this->authorize($request, $organization, Permission::ManageResources);
        $request->validate(['billing_cycle' => ['required', BillingCycle::rule()], 'paid_monthly' => ['sometimes', 'boolean'], 'timing' => ['sometimes', 'in:now,term_end']]);
        $found = $this->networks->changeBilling($this->find($organization, $network), $request->string('billing_cycle')->toString(), $request->boolean('paid_monthly'),
            $request->input('timing') === 'term_end' ? 'term_end' : 'now');

        return new JsonResponse(['data' => self::json($found->load(['region', 'offering']))]);
    }

    /** Cancels a change of billing scheduled for the end of the term. */
    public function cancelBillingSwitch(Request $request, Organization $organization, string $network): JsonResponse
    {
        $this->authorize($request, $organization, Permission::ManageResources);

        return new JsonResponse(['data' => self::json($this->networks->cancelBillingSwitch($this->find($organization, $network))->load(['region', 'offering']))]);
    }

    /** Its egress rules, and the network type's default they are exceptions to. */
    public function egressRules(Request $request, Organization $organization, string $network, EgressRules $rules): JsonResponse
    {
        $this->authorize($request, $organization, Permission::ViewResources);
        $found = $this->find($organization, $network)->load('offering');

        return new JsonResponse(['data' => array_map(self::egressJson(...), $rules->of($found)),
            /** true: everything may go out unless a rule blocks it; false: nothing may unless a rule allows it */
            'meta' => ['default_allow' => (bool) $found->offering->egress_default_allow]]);
    }

    public function addEgressRule(Request $request, Organization $organization, string $network, EgressRules $rules): JsonResponse
    {
        $this->authorize($request, $organization, Permission::ManageResources);
        $request->validate([
            'protocol' => ['required', 'in:tcp,udp,icmp,all'],
            'start_port' => ['required_if:protocol,tcp,udp', 'nullable', 'integer', 'between:1,65535'],
            'end_port' => ['nullable', 'integer', 'between:1,65535'],
            /** From these addresses of the network (the whole network when empty). */
            'cidrs' => ['sometimes', 'array', 'max:20'], 'cidrs.*' => ['string', 'regex:#^\d{1,3}(\.\d{1,3}){3}/\d{1,2}$#'],
            /** To these destinations (anywhere when empty). */
            'dest_cidrs' => ['sometimes', 'array', 'max:20'], 'dest_cidrs.*' => ['string', 'regex:#^\d{1,3}(\.\d{1,3}){3}/\d{1,2}$#'],
        ], ['cidrs.*.regex' => 'Use a range like 10.1.1.0/24.', 'dest_cidrs.*.regex' => 'Use a range like 0.0.0.0/0.']);
        $user = $request->user() instanceof User ? $request->user() : throw new AccessDeniedHttpException;
        $rule = $rules->add($this->find($organization, $network), ['protocol' => $request->string('protocol')->toString(),
            'start_port' => $request->filled('start_port') ? $request->integer('start_port') : null, 'end_port' => $request->filled('end_port') ? $request->integer('end_port') : null,
            'cidrs' => array_values(array_map('strval', (array) $request->input('cidrs', []))), 'dest_cidrs' => array_values(array_map('strval', (array) $request->input('dest_cidrs', [])))], $user);

        return new JsonResponse(['data' => self::egressJson($rule)], 201);
    }

    public function deleteEgressRule(Request $request, Organization $organization, string $egressRule, EgressRules $rules): JsonResponse
    {
        $this->authorize($request, $organization, Permission::ManageResources);
        $rule = EgressRule::query()->with('network')->where('organization_id', $organization->id)->find($egressRule) ?? throw new NotFoundHttpException;
        ProjectScope::check($request, $organization, $rule->network->project_id);

        return new JsonResponse(['data' => self::egressJson($rules->delete($rule))]);
    }

    /** @return array<string, mixed> */
    private static function egressJson(EgressRule $r): array
    {
        return ['object' => 'egress_rule', 'id' => $r->id, 'protocol' => $r->protocol, 'start_port' => $r->start_port, 'end_port' => $r->end_port, 'cidrs' => $r->cidrs,
            'dest_cidrs' => $r->dest_cidrs, 'status' => $r->status, 'busy' => $r->provider_job_id !== null, 'failure_message' => $r->failure_message];
    }

    /** Renames it (name and description); its range can't change once made. */
    public function update(Request $request, Organization $organization, string $network, NetworkEdits $edits): JsonResponse
    {
        $this->authorize($request, $organization, Permission::ManageResources);
        $request->validate([
            'name' => ['required', 'string', 'max:63', 'regex:/^[A-Za-z0-9][A-Za-z0-9._-]*$/'],
            'description' => ['nullable', 'string', 'max:255'],
        ], ['name.regex' => 'Use letters, digits, dots, dashes and underscores.']);
        $found = $edits->update($this->find($organization, $network), trim($request->string('name')->toString()), $request->filled('description') ? trim($request->string('description')->toString()) : null);

        return new JsonResponse(['data' => self::json($found->load(['region', 'offering']))]);
    }

    /** Restarts its router; with cleanup it is made again (a short outage). */
    public function restart(Request $request, Organization $organization, string $network, NetworkEdits $edits): JsonResponse
    {
        $this->authorize($request, $organization, Permission::ManageResources);
        $request->validate(['cleanup' => ['sometimes', 'boolean']]);

        return new JsonResponse(['data' => self::json($edits->restart($this->find($organization, $network), $request->boolean('cleanup'))->load(['region', 'offering']))]);
    }

    /** Deletes an empty network: its router and outbound address go with it; billing ends. */
    public function destroy(Request $request, Organization $organization, string $network): JsonResponse
    {
        $this->authorize($request, $organization, Permission::ManageResources);

        return new JsonResponse(['data' => self::json($this->networks->delete($this->find($organization, $network))->load(['region', 'offering']))]);
    }

    /** CloudBill's total for one period of a network type, and a free range suggestion for the region. */
    public function estimate(Request $request, Organization $organization): JsonResponse
    {
        $this->authorize($request, $organization, Permission::ViewResources);
        $request->validate(['offering_id' => ['required', 'uuid'], 'region_id' => ['nullable', 'uuid'], 'billing_cycle' => ['sometimes', BillingCycle::rule()], 'paid_monthly' => ['sometimes', 'boolean'], 'project_id' => ['nullable', 'uuid'], 'coupon' => ['nullable', 'string', 'max:50']]);
        $cycle = BillingCycle::from($request->string('billing_cycle', 'hourly')->toString());
        $offering = NetworkOffering::query()->offered()->find($request->string('offering_id')->toString()) ?? throw new NotFoundHttpException;
        $profile = BillingProfile::query()->where('organization_id', $organization->id)->first();
        $price = $offering->reference($cycle);
        $total = $profile?->isSetUp() && $price !== null ? $this->ordering->total($profile, [$price]) : null;
        $taken = Network::query()->where('organization_id', $organization->id)->where('project_id', $this->project($request, $organization))->where('status', '!=', 'deleted')
            ->when($request->filled('region_id'), fn ($q) => $q->where('region_id', $request->string('region_id')->toString()))->pluck('cidr')->all();

        // Yearly, paid monthly: what is charged now is the first instalment.
        $instalments = $cycle->payableMonthly() && $request->boolean('paid_monthly') && $profile?->isSetUp() && $price !== null ? $this->ordering->paidMonthly($profile, [$price]) : null;

        $coupon = app(Coupons::class)->estimatePart($profile, $request->input('coupon'), $price === null ? [] : [$price], $total, $instalments);

        return new JsonResponse(['data' => ['object' => 'network_estimate', 'billing_cycle' => $cycle->value, 'offered' => $price !== null,
            'coupon' => $coupon['coupon'] ?? null, 'total_after_coupon' => $coupon['total_after_coupon'] ?? null,
            'period' => $cycle->isHourly() ? 'month' : $cycle->unit(), 'hours' => $cycle->isHourly() ? (int) Prices::HOURS_PER_MONTH : null,
            'total' => $total, 'wallet_covers' => $total === null || $cycle->isHourly() || $profile->payment_model !== 'prepaid' ? null : $this->ordering->covers($profile, $instalments['now'] ?? $total),
            // Yearly, paid monthly (when offered): the first instalment, the year's total and how many.
            'paid_monthly' => app(Commitments::class)->rulesByCycle($offering->offeringCode()),
            'instalments' => $instalments,
            'suggested_cidr' => Networks::suggestCidr(array_values(array_map(strval(...), $taken))), 'excludes_tax' => true]]);
    }

    /**
     * @param  array<string, mixed>|null  $price
     * @return array<string, mixed>
     */
    public static function json(Network $n, ?array $price = null, ?int $machines = null): array
    {
        return [
            'object' => 'network', 'id' => $n->id, 'name' => $n->name, 'description' => $n->description, 'kind' => $n->kind, 'project' => ['id' => $n->project_id, 'name' => $n->project->name], 'status' => $n->isProvisioning() ? 'creating' : $n->status->value, 'busy' => $n->status->isBusy() || $n->pending_operation !== null, 'failure_message' => $n->failure_message,
            'region' => ['id' => $n->region->id, 'code' => $n->region->code, 'name' => $n->region->name, 'country_code' => $n->region->country_code],
            'offering' => ['id' => $n->offering->id, 'name' => $n->offering->name, 'services' => $n->offering->services, 'egress_default_allow' => $n->offering->egress_default_allow],
            'cidr' => $n->cidr, 'gateway' => $n->gateway, 'dns' => $n->gateway, 'source_nat_ip' => $n->source_nat_ip,
            // A VPC tier: its VPC (billed with it; docs/NETWORKING.md, VPCs).
            'vpc' => $n->vpc_id === null ? null : ['id' => $n->vpc_id, 'name' => (string) Vpc::query()->whereKey($n->vpc_id)->value('name')],
            'billing_cycle' => $n->billing_cycle, 'paid_monthly' => $n->paid_monthly,
            'billing_switch' => $n->billing_switch_to === null ? null : ['to' => $n->billing_switch_to, 'paid_monthly' => $n->billing_switch_paid_monthly, 'at' => $n->billing_switch_at?->toIso8601ZuluString()], 'price' => $price, 'free' => $n->price_reference === null && $n->vpc_id === null, 'machine_count' => $machines,
            'created_at' => $n->created_at->toIso8601ZuluString(), 'implemented_at' => $n->implemented_at?->toIso8601ZuluString(),
        ];
    }

    /**
     * @param  array<int, Network>  $networks
     * @return array<string, array<string, mixed>>
     */
    private function priced(Organization $organization, array $networks): array
    {
        $profile = BillingProfile::query()->where('organization_id', $organization->id)->first();
        $references = [];
        foreach ($networks as $n) {
            if ($n->status->isLive() && ($reference = PriceReference::fromArray($n->price_reference)) !== null) {
                $references[$n->id] = $reference;
            }
        }
        try {
            return $profile === null ? [] : $this->prices->quote($profile, $references);
        } catch (Throwable $exception) {
            report($exception);

            return [];
        }
    }

    private function find(Organization $organization, string $id): Network
    {
        $found = Network::query()->where('organization_id', $organization->id)->whereKey($id)->first() ?? throw new NotFoundHttpException;
        ProjectScope::check(request(), $organization, $found->project_id);   // a member limited to some projects sees only theirs

        return $found;
    }

    private function authorize(Request $request, Organization $organization, Permission $permission): void
    {
        if (! Membership::of($request, $organization)->can($permission)) {
            throw new AccessDeniedHttpException('Your role in this organization cannot do that.');
        }
    }

    /** The project a request works in: the one given (`project_id`, the organization's), else the member's current, else the default. */
    private function project(Request $request, Organization $organization): string
    {
        return app(Projects::class)->resolve($organization, $request->filled('project_id') ? $request->string('project_id')->toString() : null, Membership::of($request, $organization))->id;
    }
}
