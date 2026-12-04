<?php

declare(strict_types=1);

namespace Modules\Organizations\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Organizations\Application\OrganizationService;
use Modules\Organizations\Domain\Member;
use Modules\Organizations\Domain\Organization;
use Modules\Organizations\Domain\Permission;
use Modules\Organizations\Domain\Role;
use Modules\Organizations\Http\Membership;
use Modules\Organizations\Http\Requests\MemberRoleRequest;
use Modules\Organizations\Http\Requests\TransferOwnershipRequest;
use Modules\Organizations\Http\Resources\MemberResource;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

final readonly class MemberController
{
    public function __construct(private OrganizationService $organizations) {}

    /** Members, owner first. */
    public function index(Request $request, Organization $organization): AnonymousResourceCollection
    {
        $actor = Membership::of($request, $organization);
        if (! $actor->can(Permission::ViewMembers)) {
            throw new AccessDeniedHttpException('Your role in this organization cannot see its members.');
        }
        $members = $organization->members()->with('user')->get()
            ->sortBy(fn (Member $m): string => array_search($m->role, Role::cases(), true).$m->user->name)->values();

        return MemberResource::collection($members);
    }

    /** Changes a member's role (owner and admins; never the owner's). */
    public function update(MemberRoleRequest $request, Organization $organization, Member $member): MemberResource
    {
        $actor = Membership::of($request, $organization);
        $role = Role::from($request->string('role')->toString());

        return new MemberResource($this->organizations->changeRole($actor, $this->of($organization, $member), $role)->load('user'));
    }

    /**
     * Which projects a member (role "member") works in: all (`all_projects`), or only `project_ids`. Owner and admins.
     * Owners, admins and billing members always see every project.
     */
    public function projects(Request $request, Organization $organization, Member $member): MemberResource
    {
        if (! Membership::of($request, $organization)->can(Permission::ManageMembers)) {
            throw new AccessDeniedHttpException('Your role in this organization cannot change members.');
        }
        $member = $this->of($organization, $member);
        $request->validate(['all_projects' => ['required', 'boolean'], 'project_ids' => ['required_if:all_projects,false', 'array', 'max:100'], 'project_ids.*' => ['uuid']]);
        if ($member->role !== Role::Member) {
            throw ValidationException::withMessages(['all_projects' => 'Owners, admins and billing members always work in every project.']);
        }
        $all = $request->boolean('all_projects');
        $ids = $all ? [] : array_values(array_unique(array_map('strval', (array) $request->input('project_ids', []))));
        $known = DB::table('projects')->where('organization_id', $organization->id)->whereNull('deleted_at')->whereIn('id', $ids)->pluck('id')->all();
        if (count($known) !== count($ids) || (! $all && $ids === [])) {
            throw ValidationException::withMessages(['project_ids' => 'Choose at least one of your organization\'s projects.']);
        }
        DB::transaction(function () use ($member, $all, $ids): void {
            $member->forceFill(['all_projects' => $all])->save();
            DB::table('member_projects')->where('member_id', $member->id)->delete();
            DB::table('member_projects')->insert(array_map(static fn (string $p): array => ['member_id' => $member->id, 'project_id' => $p], $ids));
        });

        return new MemberResource($member->refresh()->load('user'));
    }

    /** Removes a member, or leaves the organization when the member is yourself. */
    public function destroy(Request $request, Organization $organization, Member $member): Response
    {
        $this->organizations->remove(Membership::of($request, $organization), $this->of($organization, $member));

        return response()->noContent();
    }

    /** Hands ownership to another member; the current owner becomes an admin. */
    public function transferOwnership(TransferOwnershipRequest $request, Organization $organization): Response
    {
        $actor = Membership::of($request, $organization);
        $target = $organization->members()->whereKey($request->string('member_id')->toString())->first() ?? throw new NotFoundHttpException;
        $this->organizations->transferOwnership($actor, $target);

        return response()->noContent();
    }

    private function of(Organization $organization, Member $member): Member
    {
        return $member->organization_id === $organization->id ? $member : throw new NotFoundHttpException;
    }
}
