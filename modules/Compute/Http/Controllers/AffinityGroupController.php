<?php

declare(strict_types=1);

namespace Modules\Compute\Http\Controllers;

use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Modules\Catalog\Domain\Region;
use Modules\Compute\Application\AffinityGroups;
use Modules\Compute\Domain\AffinityGroup;
use Modules\Organizations\Application\Projects;
use Modules\Organizations\Domain\Organization;
use Modules\Organizations\Domain\Permission;
use Modules\Organizations\Http\Membership;
use Modules\Organizations\Http\ProjectScope;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** Affinity groups of the organization's projects (docs/MACHINES.md, affinity groups). */
final readonly class AffinityGroupController
{
    public function __construct(private AffinityGroups $groups) {}

    public function index(Request $request, Organization $organization): JsonResponse
    {
        $member = Membership::of($request, $organization);
        $this->authorize($request, $organization, Permission::ViewResources);
        $request->validate(['region_id' => ['sometimes', 'uuid'], 'project_id' => ['sometimes', 'uuid']]);
        $allowed = $member->projectIds();
        $groups = AffinityGroup::query()->where('organization_id', $organization->id)->whereIn('status', ['creating', 'ready', 'deleting', 'failed'])
            ->when($allowed !== null, fn ($q) => $q->whereIn('project_id', $allowed ?? []))
            ->when($request->filled('region_id'), fn ($q) => $q->where('region_id', $request->string('region_id')->toString()))
            ->when($request->filled('project_id'), fn ($q) => $q->where('project_id', $request->string('project_id')->toString()))
            ->withCount(['machines' => fn ($q) => $q->whereNotIn('status', ['destroyed', 'failed'])])->orderBy('name')->get()
            ->map(fn (AffinityGroup $g): AffinityGroup => $this->groups->settle($g))->filter(fn (AffinityGroup $g): bool => $g->status !== 'deleted');

        return new JsonResponse(['data' => array_values($groups->map(self::json(...))->all()), 'meta' => ['types' => AffinityGroup::TYPES]]);
    }

    public function store(Request $request, Organization $organization): JsonResponse
    {
        $this->authorize($request, $organization, Permission::ManageResources);
        $request->validate([
            'region_id' => ['required', 'uuid'],
            /** The project it belongs to (the one you work in when left out). */
            'project_id' => ['nullable', 'uuid'],
            'name' => ['required', 'string', 'max:60', 'regex:/^[A-Za-z0-9][A-Za-z0-9 ._-]*$/'],
            /** host anti-affinity, non-strict host anti-affinity, host affinity or non-strict host affinity. */
            'type' => ['required', Rule::in(array_keys(AffinityGroup::TYPES))],
            'description' => ['nullable', 'string', 'max:300'],
        ]);
        $user = $request->user() instanceof User ? $request->user() : throw new AccessDeniedHttpException;
        $region = Region::query()->offered()->find($request->string('region_id')->toString()) ?? throw new NotFoundHttpException('Choose one of the offered regions.');
        $projectId = app(Projects::class)->resolve($organization, $request->filled('project_id') ? $request->string('project_id')->toString() : null, Membership::of($request, $organization))->id;
        $group = $this->groups->create($organization, $region, $projectId, trim($request->string('name')->toString()), $request->string('type')->toString(),
            $request->filled('description') ? $request->string('description')->toString() : null, $user);

        return new JsonResponse(['data' => self::json($group)], 201);
    }

    public function destroy(Request $request, Organization $organization, string $affinityGroup): JsonResponse
    {
        $this->authorize($request, $organization, Permission::ManageResources);
        $group = AffinityGroup::query()->where('organization_id', $organization->id)->find($affinityGroup) ?? throw new NotFoundHttpException;
        ProjectScope::check($request, $organization, $group->project_id);

        return new JsonResponse(['data' => self::json($this->groups->delete($group))]);
    }

    /** @return array<string, mixed> */
    public static function json(AffinityGroup $g): array
    {
        return ['object' => 'affinity_group', 'id' => $g->id, 'name' => $g->name, 'type' => $g->type, 'type_label' => AffinityGroup::TYPES[$g->type] ?? $g->type,
            'description' => $g->description, 'status' => $g->status, 'busy' => $g->provider_job_id !== null, 'failure_message' => $g->failure_message,
            'region_id' => $g->region_id, 'project_id' => $g->project_id, 'machines' => (int) ($g->machines_count ?? 0), 'created_at' => $g->created_at->toIso8601ZuluString()];
    }

    private function authorize(Request $request, Organization $organization, Permission $permission): void
    {
        if (! Membership::of($request, $organization)->can($permission)) {
            throw new AccessDeniedHttpException('Your role in this organization cannot do that.');
        }
    }
}
