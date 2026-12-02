<?php

declare(strict_types=1);

namespace Modules\Organizations\Http\Controllers;

use App\Models\User;
use App\Support\SquareImage;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Modules\Organizations\Application\Projects;
use Modules\Organizations\Domain\Member;
use Modules\Organizations\Domain\Organization;
use Modules\Organizations\Domain\Permission;
use Modules\Organizations\Domain\Project;
use Modules\Organizations\Http\Membership;
use Modules\Organizations\Http\ProjectScope;
use Modules\Organizations\Http\Requests\ProjectRequest;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** Projects: members see them all; managing resources lets you create and edit them; owners and admins delete them. */
final readonly class ProjectController
{
    public function __construct(private Projects $projects) {}

    public function index(Request $request, Organization $organization): JsonResponse
    {
        $member = $this->member($request, $organization, Permission::ViewResources);
        $this->projects->defaultFor($organization);
        $allowed = $member->projectIds();   // a member limited to some projects sees only those
        $list = Project::query()->where('organization_id', $organization->id)->when($allowed !== null, fn ($q) => $q->whereIn('id', $allowed ?? []))->orderByDesc('is_default')->orderBy('name')->get();

        return new JsonResponse(['data' => array_values($list->map(fn (Project $p): array => $this->json($p))->all()), 'current_project_id' => $member->current_project_id]);
    }

    public function store(ProjectRequest $request, Organization $organization): JsonResponse
    {
        $this->member($request, $organization, Permission::ManageResources);
        $user = $request->user();

        $project = $this->projects->create($organization, $user instanceof User ? $user : throw new \LogicException, $request->project() + ['name' => '']);

        return new JsonResponse(['data' => $this->json($project)], 201);
    }

    public function show(Request $request, Organization $organization, string $project): JsonResponse
    {
        $this->member($request, $organization, Permission::ViewResources);

        return new JsonResponse(['data' => $this->json($this->find($organization, $project))]);
    }

    public function update(ProjectRequest $request, Organization $organization, string $project): JsonResponse
    {
        $this->member($request, $organization, Permission::ManageResources);

        return new JsonResponse(['data' => $this->json($this->projects->update($this->find($organization, $project), $request->project()))]);
    }

    /**
     * The project's own limits, within the organization's (which always apply too); null: none of its own. Owner and
     * admins, so a member can't raise the project they work in.
     */
    public function limits(Request $request, Organization $organization, string $project): JsonResponse
    {
        $this->member($request, $organization, Permission::UpdateOrganization);
        $limits = $request->validate(array_fill_keys(self::LIMITS, ['present', 'nullable', 'integer', 'min:0', 'max:1000000']));
        $found = $this->find($organization, $project);
        $found->forceFill($limits)->save();

        return new JsonResponse(['data' => $this->json($found)]);
    }

    private const LIMITS = ['max_machines', 'max_vcpus', 'max_volume_gb', 'max_networks'];

    public function destroy(Request $request, Organization $organization, string $project): JsonResponse
    {
        $this->member($request, $organization, Permission::UpdateOrganization);
        $this->projects->delete($this->find($organization, $project));

        return new JsonResponse(null, 204);
    }

    /** An image instead of the icon (square, 128 px). */
    public function storeIcon(Request $request, Organization $organization, string $project): JsonResponse
    {
        $this->member($request, $organization, Permission::ManageResources);
        $request->validate(['image' => SquareImage::rules()]);
        $found = $this->find($organization, $project);
        $path = SquareImage::store($request->file('image'), 'project-icons', 'image', 128);
        if ($found->icon_path !== null) {
            Storage::disk('public')->delete($found->icon_path);
        }
        $found->forceFill(['icon_path' => $path])->save();

        return new JsonResponse(['data' => $this->json($found)]);
    }

    public function destroyIcon(Request $request, Organization $organization, string $project): JsonResponse
    {
        $this->member($request, $organization, Permission::ManageResources);
        $found = $this->find($organization, $project);
        if ($found->icon_path !== null) {
            Storage::disk('public')->delete($found->icon_path);
            $found->forceFill(['icon_path' => null])->save();
        }

        return new JsonResponse(['data' => $this->json($found)]);
    }

    /** The project you work in (lists and new resources follow it); `project_id` null: all projects. */
    public function current(Request $request, Organization $organization): JsonResponse
    {
        $member = $this->member($request, $organization, Permission::ViewResources);
        $request->validate(['project_id' => ['present', 'nullable', 'uuid']]);
        $id = $request->string('project_id')->toString() ?: null;
        if ($id !== null) {
            $this->find($organization, $id);
        }
        $member->forceFill(['current_project_id' => $id])->save();

        return new JsonResponse(['data' => ['current_project_id' => $id]]);
    }

    /** @return array<string, mixed> */
    private function json(Project $p): array
    {
        return ['object' => 'project', 'id' => $p->id, 'name' => $p->name, 'description' => $p->description, 'purpose' => $p->purpose, 'icon' => $p->icon, 'color' => $p->color,
            'icon_url' => $p->icon_path === null ? null : Storage::disk('public')->url($p->icon_path), 'is_default' => $p->is_default,
            'resources' => $this->projects->counts($p), 'limits' => array_map(fn (string $k): ?int => $p->{$k}, array_combine(self::LIMITS, self::LIMITS)),
            'created_at' => $p->created_at->toIso8601ZuluString()];
    }

    private function find(Organization $organization, string $id): Project
    {
        $found = Project::query()->where('organization_id', $organization->id)->whereKey($id)->first() ?? throw new NotFoundHttpException;
        ProjectScope::check(request(), $organization, $found->id);

        return $found;
    }

    private function member(Request $request, Organization $organization, Permission $permission): Member
    {
        $member = Membership::of($request, $organization);
        if (! $member->can($permission)) {
            throw new AccessDeniedHttpException('Your role in this organization cannot do that.');
        }

        return $member;
    }
}
