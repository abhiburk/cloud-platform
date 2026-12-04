<?php

declare(strict_types=1);

namespace Modules\Network\Http\Controllers;

use App\Http\FilteredPage;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use LogicException;
use Modules\Billing\Application\Prices;
use Modules\Billing\Domain\BillingProfile;
use Modules\Compute\Domain\Machine;
use Modules\Network\Application\NetworkEdits;
use Modules\Network\Application\Vpcs;
use Modules\Network\Domain\Network;
use Modules\Network\Domain\Vpc;
use Modules\Network\Http\Requests\VpcRequest;
use Modules\Network\Http\Requests\VpcTierRequest;
use Modules\Organizations\Application\Projects;
use Modules\Organizations\Domain\Organization;
use Modules\Organizations\Domain\Permission;
use Modules\Organizations\Http\Membership;
use Modules\Quotas\Application\Quotas;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** VPCs and their tiers (docs/NETWORKING.md, VPCs). */
final class VpcController
{
    public function __construct(private Vpcs $vpcs) {}

    /** The organization's VPCs (deleted ones for 7 days), each with its tiers. */
    public function index(Request $request, Organization $organization): JsonResponse
    {
        $this->authorize($request, $organization, Permission::ViewResources);
        $request->validate(['project_id' => ['nullable', 'uuid']]);
        $page = FilteredPage::of($request, Vpc::query()->where('organization_id', $organization->id)
            ->when(Membership::of($request, $organization)->projectIds() !== null, fn ($q) => $q->whereIn('project_id', Membership::of($request, $organization)->projectIds() ?? []))
            ->when($request->filled('project_id'), fn ($q) => $q->where('project_id', $request->string('project_id')->toString()))
            ->where(fn ($q) => $q->whereNotIn('status', ['deleted', 'failed'])->orWhere('updated_at', '>', now()->subDays(7)))->latest()->orderByDesc('id'), [
                'live' => fn ($q) => $q->whereIn('status', ['creating', 'ready', 'deleting']),
                'gone' => fn ($q) => $q->whereIn('status', ['deleted', 'failed']),
            ]);
        $list = $page->items->map(fn (Vpc $v): Vpc => $v->status->isBusy() ? $this->vpcs->refresh($v) : $v);

        return new JsonResponse(['data' => array_values($list->map(fn (Vpc $v): array => self::json($v->load(['region', 'type', 'project'])))->all()), 'meta' => $page->meta,
            'limits' => ['max_vpcs' => app(Quotas::class)->limit($organization->id, 'network.vpcs')]]);
    }

    /** Creates a VPC (billed from when it is ready). `billing.ready`. */
    public function store(VpcRequest $request, Organization $organization): JsonResponse
    {
        $this->authorize($request, $organization, Permission::ManageResources);
        $vpc = $this->vpcs->create($organization, $this->user($request), [...$request->vpc(), 'project_id' => $this->project($request, $organization)]);

        return new JsonResponse(['data' => self::json($vpc->load(['region', 'type', 'project']))], 201);
    }

    public function show(Request $request, Organization $organization, string $vpc): JsonResponse
    {
        $this->authorize($request, $organization, Permission::ViewResources);

        $profile = BillingProfile::query()->where('organization_id', $organization->id)->first();
        $tier = Vpcs::tierPrice();
        // What a new tier costs this customer (the Add tier summary); null: tiers are free here.
        $tierPrice = $tier === null || $profile === null ? null : (app(Prices::class)->quote($profile, ['t' => $tier])['t'] ?? null);

        return new JsonResponse(['data' => [...self::json($this->vpcs->refresh($this->find($request, $organization, $vpc))->load(['region', 'type', 'project'])),
            'tier_price' => $tierPrice, 'tiers_billed' => $tier !== null]]);
    }

    /** Deletes the VPC once it has no tiers. */
    /** Renames it (name and description). */
    public function update(Request $request, Organization $organization, string $vpc, NetworkEdits $edits): JsonResponse
    {
        $this->authorize($request, $organization, Permission::ManageResources);
        $request->validate([
            'name' => ['required', 'string', 'max:63', 'regex:/^[A-Za-z0-9][A-Za-z0-9._-]*$/'],
            'description' => ['nullable', 'string', 'max:255'],
        ], ['name.regex' => 'Use letters, digits, dots, dashes and underscores.']);
        $found = $edits->update($this->find($request, $organization, $vpc), trim($request->string('name')->toString()), $request->filled('description') ? trim($request->string('description')->toString()) : null);

        return new JsonResponse(['data' => self::json($found->load(['region', 'type', 'project']))]);
    }

    /** Restarts its router; with cleanup it is made again (a short outage for all its tiers). */
    public function restart(Request $request, Organization $organization, string $vpc, NetworkEdits $edits): JsonResponse
    {
        $this->authorize($request, $organization, Permission::ManageResources);
        $request->validate(['cleanup' => ['sometimes', 'boolean']]);

        return new JsonResponse(['data' => self::json($edits->restart($this->find($request, $organization, $vpc), $request->boolean('cleanup'))->load(['region', 'type', 'project']))]);
    }

    public function destroy(Request $request, Organization $organization, string $vpc): JsonResponse
    {
        $this->authorize($request, $organization, Permission::ManageResources);

        return new JsonResponse(['data' => self::json($this->vpcs->delete($this->find($request, $organization, $vpc))->load(['region', 'type', 'project']))]);
    }

    /** Adds a tier (a network in the VPC) for machines. Delete a tier as any network. */
    public function storeTier(VpcTierRequest $request, Organization $organization, string $vpc): JsonResponse
    {
        $this->authorize($request, $organization, Permission::ManageResources);
        $found = $this->find($request, $organization, $vpc);
        $tier = $this->vpcs->addTier($found, $this->user($request), $request->tier());

        return new JsonResponse(['data' => self::tierJson($tier, 0)], 201);
    }

    /** @return array<string, mixed> */
    public static function json(Vpc $v): array
    {
        $tiers = Network::query()->where('vpc_id', $v->id)->where('status', '!=', 'deleted')->orderBy('created_at')->get();
        $machines = Machine::query()->whereIn('network_id', $tiers->modelKeys())->whereNotIn('status', ['destroyed', 'failed'])->selectRaw('network_id, count(*) as n')->groupBy('network_id')->pluck('n', 'network_id');

        return [
            'object' => 'vpc', 'id' => $v->id, 'name' => $v->name, 'description' => $v->description, 'cidr' => $v->cidr, 'status' => $v->status->value, 'busy' => $v->status->isBusy() || $v->pending_operation !== null, 'failure_message' => $v->failure_message,
            'project' => ['id' => $v->project_id, 'name' => $v->project->name], 'region' => ['id' => $v->region->id, 'code' => $v->region->code, 'name' => $v->region->name, 'country_code' => $v->region->country_code],
            'type' => ['id' => $v->type->id, 'name' => $v->type->name], 'source_nat_ip' => $v->source_nat_ip, 'billing_cycle' => $v->billing_cycle, 'paid_monthly' => $v->paid_monthly,
            'tiers' => array_values($tiers->map(fn (Network $t): array => self::tierJson($t, (int) ($machines[$t->id] ?? 0)))->all()),
            'created_at' => $v->created_at->toIso8601ZuluString(), 'ready_at' => $v->ready_at?->toIso8601ZuluString(),
        ];
    }

    /** @return array<string, mixed> */
    private static function tierJson(Network $t, int $machines): array
    {
        return ['object' => 'vpc_tier', 'id' => $t->id, 'name' => $t->name, 'cidr' => $t->cidr, 'gateway' => $t->gateway, 'status' => $t->status->value, 'machine_count' => $machines, 'billed' => $t->price_reference !== null];
    }

    private function find(Request $request, Organization $organization, string $id): Vpc
    {
        $vpc = Vpc::query()->where('organization_id', $organization->id)->find($id) ?? throw new NotFoundHttpException;
        $allowed = Membership::of($request, $organization)->projectIds();
        if ($allowed !== null && ! in_array($vpc->project_id, $allowed, true)) {
            throw new NotFoundHttpException;
        }

        return $vpc;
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

        return $user instanceof User ? $user : throw new LogicException('Not signed in.');
    }

    private function project(Request $request, Organization $organization): string
    {
        return app(Projects::class)->resolve($organization, $request->filled('project_id') ? $request->string('project_id')->toString() : null, Membership::of($request, $organization))->id;
    }
}
