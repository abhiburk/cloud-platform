<?php

declare(strict_types=1);

namespace Modules\Network\Http\Controllers;

use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Catalog\Domain\Region;
use Modules\Network\Application\SecurityGroups;
use Modules\Network\Domain\SecurityGroup;
use Modules\Network\Domain\SecurityGroupRule;
use Modules\Organizations\Application\Projects;
use Modules\Organizations\Domain\Organization;
use Modules\Organizations\Domain\Permission;
use Modules\Organizations\Http\Membership;
use Modules\Organizations\Http\ProjectScope;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** Security groups and their rules (docs/NETWORKING.md, security groups). */
final readonly class SecurityGroupController
{
    public function __construct(private SecurityGroups $groups) {}

    public function index(Request $request, Organization $organization): JsonResponse
    {
        $member = Membership::of($request, $organization);
        $this->authorize($request, $organization, Permission::ViewResources);
        $request->validate(['region_id' => ['sometimes', 'uuid'], 'project_id' => ['sometimes', 'uuid']]);
        $allowed = $member->projectIds();
        $groups = SecurityGroup::query()->where('organization_id', $organization->id)->where('status', 'ready')
            ->when($allowed !== null, fn ($q) => $q->whereIn('project_id', $allowed ?? []))
            ->when($request->filled('region_id'), fn ($q) => $q->where('region_id', $request->string('region_id')->toString()))
            ->when($request->filled('project_id'), fn ($q) => $q->where('project_id', $request->string('project_id')->toString()))
            ->withCount(['machines' => fn ($q) => $q->whereNotIn('status', ['destroyed', 'failed'])])->orderBy('name')->get();
        $groups->each(fn (SecurityGroup $g) => $this->groups->settle($g));

        return new JsonResponse(['data' => array_values($groups->map(fn (SecurityGroup $g): array => self::json($g))->all())]);
    }

    public function show(Request $request, Organization $organization, string $securityGroup): JsonResponse
    {
        $this->authorize($request, $organization, Permission::ViewResources);
        $group = $this->find($request, $organization, $securityGroup);
        $this->groups->settle($group);

        return new JsonResponse(['data' => self::json($group->loadCount(['machines' => fn ($q) => $q->whereNotIn('status', ['destroyed', 'failed'])]))]);
    }

    public function store(Request $request, Organization $organization): JsonResponse
    {
        $this->authorize($request, $organization, Permission::ManageResources);
        $request->validate([
            'region_id' => ['required', 'uuid'],
            'project_id' => ['nullable', 'uuid'],
            'name' => ['required', 'string', 'max:60', 'regex:/^[A-Za-z0-9][A-Za-z0-9 ._-]*$/'],
            'description' => ['nullable', 'string', 'max:255'],
        ]);
        $user = $request->user() instanceof User ? $request->user() : throw new AccessDeniedHttpException;
        $region = Region::query()->offered()->find($request->string('region_id')->toString()) ?? throw new NotFoundHttpException('Choose one of the offered regions.');
        $projectId = app(Projects::class)->resolve($organization, $request->filled('project_id') ? $request->string('project_id')->toString() : null, Membership::of($request, $organization))->id;
        $group = $this->groups->create($organization, $region, $projectId, trim($request->string('name')->toString()), $request->filled('description') ? $request->string('description')->toString() : null, $user);

        return new JsonResponse(['data' => self::json($group)], 201);
    }

    public function update(Request $request, Organization $organization, string $securityGroup): JsonResponse
    {
        $this->authorize($request, $organization, Permission::ManageResources);
        $request->validate(['name' => ['required', 'string', 'max:60', 'regex:/^[A-Za-z0-9][A-Za-z0-9 ._-]*$/']]);
        $group = $this->groups->rename($this->find($request, $organization, $securityGroup), trim($request->string('name')->toString()));

        return new JsonResponse(['data' => self::json($group->loadCount(['machines' => fn ($q) => $q->whereNotIn('status', ['destroyed', 'failed'])]))]);
    }

    public function destroy(Request $request, Organization $organization, string $securityGroup): JsonResponse
    {
        $this->authorize($request, $organization, Permission::ManageResources);
        $this->groups->delete($this->find($request, $organization, $securityGroup));

        return new JsonResponse(null, 204);
    }

    public function addRule(Request $request, Organization $organization, string $securityGroup): JsonResponse
    {
        $this->authorize($request, $organization, Permission::ManageResources);
        $request->validate([
            /** ingress (traffic in, from the CIDR) or egress (traffic out, to it). */
            'direction' => ['required', 'in:ingress,egress'],
            'protocol' => ['required', 'in:tcp,udp,icmp,all'],
            'start_port' => ['required_if:protocol,tcp,udp', 'nullable', 'integer', 'between:1,65535'],
            'end_port' => ['nullable', 'integer', 'between:1,65535'],
            'cidr' => ['required', 'string', 'regex:#^\d{1,3}(\.\d{1,3}){3}/\d{1,2}$#'],
        ], ['cidr.regex' => 'Use a range like 0.0.0.0/0 or 203.0.113.0/24.']);
        $rule = $this->groups->addRule($this->find($request, $organization, $securityGroup), ['direction' => $request->string('direction')->toString(),
            'protocol' => $request->string('protocol')->toString(), 'start_port' => $request->filled('start_port') ? $request->integer('start_port') : null,
            'end_port' => $request->filled('end_port') ? $request->integer('end_port') : null, 'cidr' => $request->string('cidr')->toString()]);

        return new JsonResponse(['data' => self::rule($rule)], 201);
    }

    public function removeRule(Request $request, Organization $organization, string $securityGroupRule): JsonResponse
    {
        $this->authorize($request, $organization, Permission::ManageResources);
        $rule = SecurityGroupRule::query()->with('securityGroup')->find($securityGroupRule);
        if ($rule === null || $rule->securityGroup->organization_id !== $organization->id) {
            throw new NotFoundHttpException;
        }
        ProjectScope::check($request, $organization, $rule->securityGroup->project_id);

        return new JsonResponse(['data' => self::rule($this->groups->removeRule($rule))]);
    }

    /** @return array<string, mixed> */
    private static function json(SecurityGroup $g): array
    {
        $rules = SecurityGroupRule::query()->where('security_group_id', $g->id)->whereIn('status', ['adding', 'active', 'deleting', 'failed'])->orderBy('created_at')->get();

        return ['object' => 'security_group', 'id' => $g->id, 'name' => $g->name, 'description' => $g->description, 'region_id' => $g->region_id, 'project_id' => $g->project_id,
            'machines' => (int) ($g->machines_count ?? 0), 'rules' => array_values($rules->map(self::rule(...))->all()), 'created_at' => $g->created_at->toIso8601ZuluString()];
    }

    /** @return array<string, mixed> */
    private static function rule(SecurityGroupRule $r): array
    {
        return ['object' => 'security_group_rule', 'id' => $r->id, 'direction' => $r->direction, 'protocol' => $r->protocol, 'start_port' => $r->start_port, 'end_port' => $r->end_port,
            'cidr' => $r->cidr, 'status' => $r->status, 'busy' => $r->provider_job_id !== null, 'failure_message' => $r->failure_message];
    }

    private function find(Request $request, Organization $organization, string $id): SecurityGroup
    {
        $group = SecurityGroup::query()->where('organization_id', $organization->id)->where('status', 'ready')->find($id) ?? throw new NotFoundHttpException;
        ProjectScope::check($request, $organization, $group->project_id);

        return $group;
    }

    private function authorize(Request $request, Organization $organization, Permission $permission): void
    {
        if (! Membership::of($request, $organization)->can($permission)) {
            throw new AccessDeniedHttpException('Your role in this organization cannot do that.');
        }
    }
}
