<?php

declare(strict_types=1);

namespace Modules\Organizations\Http\Controllers;

use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Organizations\Application\OrganizationService;
use Modules\Organizations\Domain\Member;
use Modules\Organizations\Domain\Organization;
use Modules\Organizations\Http\Membership;
use Modules\Organizations\Http\Requests\OrganizationRequest;
use Modules\Organizations\Http\Resources\OrganizationResource;

final readonly class OrganizationController
{
    public function __construct(private OrganizationService $organizations) {}

    /** The organizations the signed-in user belongs to. */
    public function index(Request $request): JsonResponse
    {
        $members = Member::query()->with('organization')->where('user_id', $this->user($request)->id)->orderBy('created_at')->get();

        return new JsonResponse(['data' => $members->map(fn (Member $m): OrganizationResource => new OrganizationResource($m->organization, $m))->values()]);
    }

    /** Creates an organization; its creator becomes the owner and it becomes their current one. */
    public function store(OrganizationRequest $request): JsonResponse
    {
        $user = $this->user($request);
        $organization = $this->organizations->create($user, $request->string('name')->trim()->toString());

        return (new OrganizationResource($organization, $organization->memberFor($user) ?? throw new \LogicException))->response()->setStatusCode(201);
    }

    public function show(Request $request, Organization $organization): OrganizationResource
    {
        return new OrganizationResource($organization, Membership::of($request, $organization));
    }

    /** Renames the organization (owner and admins). */
    public function update(OrganizationRequest $request, Organization $organization): OrganizationResource
    {
        $member = Membership::of($request, $organization);

        return new OrganizationResource($this->organizations->rename($member, $organization, $request->string('name')->trim()->toString()), $member);
    }

    /** Makes this the user's current organization (what the portal shows). */
    public function switch(Request $request, Organization $organization): OrganizationResource
    {
        $member = Membership::of($request, $organization);
        $this->organizations->switchTo($this->user($request), $member);

        return new OrganizationResource($organization, $member);
    }

    private function user(Request $request): User
    {
        $user = $request->user();

        return $user instanceof User ? $user : throw new \LogicException('Route requires a signed-in user.');
    }
}
