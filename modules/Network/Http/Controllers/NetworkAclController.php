<?php

declare(strict_types=1);

namespace Modules\Network\Http\Controllers;

use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Network\Application\NetworkAcls;
use Modules\Network\Domain\Network;
use Modules\Network\Domain\NetworkAclList;
use Modules\Network\Domain\NetworkAclRule;
use Modules\Network\Domain\Vpc;
use Modules\Network\Http\Requests\NetworkAclRuleRequest;
use Modules\Organizations\Domain\Organization;
use Modules\Organizations\Domain\Permission;
use Modules\Organizations\Http\Membership;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** Network ACLs (docs/NETWORKING.md, VPCs): a VPC's lists and their rules, and the list each tier uses. */
final class NetworkAclController
{
    public function __construct(private NetworkAcls $acls) {}

    /** The tier's ACL: a built-in default (allow all, deny all) or one of its VPC's lists with its rules. */
    public function index(Request $request, Organization $organization, string $network): JsonResponse
    {
        $this->authorize($request, $organization, Permission::ViewResources);
        $tier = $this->acls->settle($this->tier($request, $organization, $network));

        return new JsonResponse(['data' => self::json($tier)]);
    }

    /** A rule into the list the tier uses (a tier on a default gets a list of its own first). */
    public function store(NetworkAclRuleRequest $request, Organization $organization, string $network): JsonResponse
    {
        $this->authorize($request, $organization, Permission::ManageResources);
        $user = $request->user();
        $rule = $this->acls->addTierRule($this->tier($request, $organization, $network), $request->rule(), $user instanceof User ? $user->id : null);

        return new JsonResponse(['data' => self::rule($rule)], 201);
    }

    /** Switch the tier to one of its VPC's lists, or to default_allow / default_deny. */
    public function replace(Request $request, Organization $organization, string $network): JsonResponse
    {
        $this->authorize($request, $organization, Permission::ManageResources);
        $request->validate(['acl_list_id' => ['required', 'string', 'max:40']]);
        $tier = $this->tier($request, $organization, $network);
        $to = $request->string('acl_list_id')->toString();
        $target = match ($to) {
            'default_allow' => 'allow',
            'default_deny' => 'deny',
            default => NetworkAclList::query()->with('vpc')->where('organization_id', $organization->id)->where('vpc_id', $tier->vpc_id)->find($to)
                ?? throw new NotFoundHttpException('No such ACL list in the tier\'s VPC.'),
        };

        return new JsonResponse(['data' => self::json($this->acls->assign($tier, $target))]);
    }

    public function update(NetworkAclRuleRequest $request, Organization $organization, string $networkAclRule): JsonResponse
    {
        $this->authorize($request, $organization, Permission::ManageResources);
        $rule = NetworkAclRule::query()->with('list.vpc')->where('organization_id', $organization->id)->find($networkAclRule) ?? throw new NotFoundHttpException;
        $this->vpc($request, $organization, $rule->list->vpc_id);

        return new JsonResponse(['data' => self::rule($this->acls->updateRule($rule, $request->rule()))]);
    }

    public function destroy(Request $request, Organization $organization, string $networkAclRule): JsonResponse
    {
        $this->authorize($request, $organization, Permission::ManageResources);
        $rule = NetworkAclRule::query()->with('list.vpc')->where('organization_id', $organization->id)->find($networkAclRule) ?? throw new NotFoundHttpException;
        $this->vpc($request, $organization, $rule->list->vpc_id);

        return new JsonResponse(['data' => self::rule($this->acls->deleteRule($rule))]);
    }

    /** A VPC's ACL lists (CloudStack's VPC → Network ACL lists): the built-in defaults, then its own with their rules and tiers. */
    public function lists(Request $request, Organization $organization, string $vpc): JsonResponse
    {
        $this->authorize($request, $organization, Permission::ViewResources);
        $found = $this->vpc($request, $organization, $vpc);
        $lists = NetworkAclList::query()->with('vpc')->where('vpc_id', $found->id)->where('status', '!=', 'deleted')
            ->where(fn ($q) => $q->where('status', '!=', 'failed')->orWhere('updated_at', '>', now()->subDay()))->orderBy('created_at')->get()
            ->map(fn (NetworkAclList $l): NetworkAclList => $this->acls->settleList($l))->filter(fn (NetworkAclList $l): bool => $l->status !== 'deleted');
        $tiers = Network::query()->where('vpc_id', $found->id)->where('status', '!=', 'deleted')->get(['id', 'name', 'acl_list_id', 'acl_default']);
        $uses = fn (?string $list, ?string $default = null): array => array_values($tiers->filter(fn (Network $t): bool => $list !== null ? $t->acl_list_id === $list
            : ($t->acl_list_id === null && $t->acl_default === $default))->map(fn (Network $t): array => ['id' => $t->id, 'name' => $t->name])->all());

        return new JsonResponse(['data' => [
            ['object' => 'network_acl_list', 'id' => 'default_allow', 'name' => 'default_allow', 'description' => 'Built in: everything is allowed, in and out.', 'built_in' => true,
                'status' => 'ready', 'busy' => false, 'failure_message' => null, 'rules' => [], 'tiers' => $uses(null, null)],
            ['object' => 'network_acl_list', 'id' => 'default_deny', 'name' => 'default_deny', 'description' => 'Built in: everything is denied, in and out.', 'built_in' => true,
                'status' => 'ready', 'busy' => false, 'failure_message' => null, 'rules' => [], 'tiers' => $uses(null, 'deny')],
            ...array_values($lists->map(fn (NetworkAclList $l): array => self::list($l, $uses($l->id)))->all()),
        ]]);
    }

    /** Every ACL list of the organization's VPCs (the Network → Network ACL lists page), with its VPC and the tiers using it. */
    public function all(Request $request, Organization $organization): JsonResponse
    {
        $this->authorize($request, $organization, Permission::ViewResources);
        $allowed = Membership::of($request, $organization)->projectIds();
        $vpcIds = Vpc::query()->where('organization_id', $organization->id)->where('status', '!=', 'deleted')->when($allowed !== null, fn ($q) => $q->whereIn('project_id', $allowed ?? []))->pluck('name', 'id');
        $lists = NetworkAclList::query()->with('vpc')->whereIn('vpc_id', $vpcIds->keys())->whereNotIn('status', ['deleted', 'failed'])->orderBy('created_at')->get()
            ->map(fn (NetworkAclList $l): NetworkAclList => $this->acls->settleList($l))->filter(fn (NetworkAclList $l): bool => $l->status !== 'deleted');
        $tiers = Network::query()->whereIn('vpc_id', $vpcIds->keys())->where('status', '!=', 'deleted')->whereNotNull('acl_list_id')->get(['id', 'name', 'acl_list_id']);

        return new JsonResponse(['data' => array_values($lists->map(fn (NetworkAclList $l): array => [...self::list($l, array_values($tiers->where('acl_list_id', $l->id)
            ->map(fn (Network $t): array => ['id' => $t->id, 'name' => $t->name])->all())), 'vpc' => ['id' => $l->vpc_id, 'name' => $vpcIds[$l->vpc_id] ?? null]])->all())]);
    }

    public function storeList(Request $request, Organization $organization, string $vpc): JsonResponse
    {
        $this->authorize($request, $organization, Permission::ManageResources);
        $request->validate([
            /** Lowercase letters, numbers and hyphens. */
            'name' => ['required', 'string', 'max:63', 'regex:/^[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?$/D'],
            'description' => ['nullable', 'string', 'max:255'],
        ], ['name.regex' => 'Use lowercase letters, numbers and hyphens (not at the start or end), like web-in.']);
        $user = $request->user();
        $list = $this->acls->createList($this->vpc($request, $organization, $vpc), $request->string('name')->toString(),
            $request->filled('description') ? $request->string('description')->toString() : null, $user instanceof User ? $user->id : null);

        return new JsonResponse(['data' => self::list($list->load('vpc'), [])], 201);
    }

    public function updateList(Request $request, Organization $organization, string $aclList): JsonResponse
    {
        $this->authorize($request, $organization, Permission::ManageResources);
        $request->validate([
            /** Lowercase letters, numbers and hyphens. */
            'name' => ['required', 'string', 'max:63', 'regex:/^[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?$/D'],
            'description' => ['nullable', 'string', 'max:255'],
        ], ['name.regex' => 'Use lowercase letters, numbers and hyphens (not at the start or end), like web-in.']);
        $list = $this->acls->updateList($this->findList($request, $organization, $aclList), $request->string('name')->toString(),
            $request->filled('description') ? $request->string('description')->toString() : null);

        return new JsonResponse(['data' => self::list($list->load('vpc'), array_values(Network::query()->where('acl_list_id', $list->id)->where('status', '!=', 'deleted')->get(['id', 'name'])
            ->map(fn (Network $t): array => ['id' => $t->id, 'name' => $t->name])->all()))]);
    }

    public function destroyList(Request $request, Organization $organization, string $aclList): JsonResponse
    {
        $this->authorize($request, $organization, Permission::ManageResources);
        $list = $this->findList($request, $organization, $aclList);

        return new JsonResponse(['data' => self::list($this->acls->deleteList($list), [])]);
    }

    public function storeListRule(NetworkAclRuleRequest $request, Organization $organization, string $aclList): JsonResponse
    {
        $this->authorize($request, $organization, Permission::ManageResources);
        $user = $request->user();
        $rule = $this->acls->addRule($this->findList($request, $organization, $aclList), $request->rule(), $user instanceof User ? $user->id : null);

        return new JsonResponse(['data' => self::rule($rule)], 201);
    }

    /** @return array<string, mixed> */
    private static function json(Network $tier): array
    {
        $list = $tier->acl_list_id === null ? null : NetworkAclList::query()->find($tier->acl_list_id);
        $rules = $list === null ? collect() : NetworkAclRule::query()->where('acl_list_id', $list->id)->where('status', '!=', 'deleted')->orderBy('number')->get();

        return ['object' => 'network_acl', 'network_id' => $tier->id, 'vpc_id' => $tier->vpc_id,
            /** allow_all / deny_all: a built-in default; rules: the list's rules */
            'mode' => $list !== null ? 'rules' : ($tier->acl_default === 'deny' ? 'deny_all' : 'allow_all'),
            'list' => $list === null ? null : ['id' => $list->id, 'name' => $list->name, 'status' => $list->status],
            'busy' => $tier->acl_job_id !== null || $tier->acl_state !== null || $rules->contains(fn (NetworkAclRule $r): bool => in_array($r->status, ['waiting', 'adding', 'deleting'], true)),
            'rules' => array_values($rules->map(self::rule(...))->all())];
    }

    /**
     * @param  list<array{id: string, name: string}>  $tiers
     * @return array<string, mixed>
     */
    private static function list(NetworkAclList $l, array $tiers): array
    {
        $rules = NetworkAclRule::query()->where('acl_list_id', $l->id)->where('status', '!=', 'deleted')->orderBy('number')->get();

        return ['object' => 'network_acl_list', 'id' => $l->id, 'name' => $l->name, 'description' => $l->description, 'built_in' => false, 'status' => $l->status,
            'busy' => $l->provider_job_id !== null || $rules->contains(fn (NetworkAclRule $r): bool => in_array($r->status, ['waiting', 'adding', 'deleting'], true)),
            'failure_message' => $l->failure_message, 'rules' => array_values($rules->map(self::rule(...))->all()), 'tiers' => $tiers];
    }

    /** @return array<string, mixed> */
    private static function rule(NetworkAclRule $r): array
    {
        return ['object' => 'network_acl_rule', 'id' => $r->id, 'number' => $r->number, 'protocol' => $r->protocol, 'start_port' => $r->start_port, 'end_port' => $r->end_port,
            'cidrs' => $r->cidrs, 'action' => $r->action, 'direction' => $r->direction, 'icmp_type' => $r->icmp_type, 'icmp_code' => $r->icmp_code, 'reason' => $r->reason,
            'status' => $r->status, 'failure_message' => $r->failure_message];
    }

    private function findList(Request $request, Organization $organization, string $id): NetworkAclList
    {
        $list = NetworkAclList::query()->with('vpc')->where('organization_id', $organization->id)->find($id) ?? throw new NotFoundHttpException;
        $this->vpc($request, $organization, $list->vpc_id);

        return $list;
    }

    private function vpc(Request $request, Organization $organization, string $id): Vpc
    {
        $vpc = Vpc::query()->where('organization_id', $organization->id)->find($id) ?? throw new NotFoundHttpException;
        $allowed = Membership::of($request, $organization)->projectIds();
        if ($allowed !== null && ! in_array($vpc->project_id, $allowed, true)) {
            throw new NotFoundHttpException;
        }

        return $vpc;
    }

    private function tier(Request $request, Organization $organization, string $id): Network
    {
        $tier = Network::query()->where('organization_id', $organization->id)->whereNotNull('vpc_id')->where('status', '!=', 'deleted')->find($id) ?? throw new NotFoundHttpException;
        $allowed = Membership::of($request, $organization)->projectIds();
        if ($allowed !== null && ! in_array($tier->project_id, $allowed, true)) {
            throw new NotFoundHttpException;
        }

        return $tier;
    }

    private function authorize(Request $request, Organization $organization, Permission $permission): void
    {
        if (! Membership::of($request, $organization)->can($permission)) {
            throw new AccessDeniedHttpException('Your role in this organization cannot do that.');
        }
    }
}
