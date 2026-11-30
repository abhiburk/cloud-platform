<?php

declare(strict_types=1);

namespace Modules\Organizations\Http\Controllers;

use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Modules\Organizations\Application\OrganizationService;
use Modules\Organizations\Domain\Invitation;
use Modules\Organizations\Domain\Organization;
use Modules\Organizations\Domain\Permission;
use Modules\Organizations\Domain\Role;
use Modules\Organizations\Http\Membership;
use Modules\Organizations\Http\Requests\InvitationRequest;
use Modules\Organizations\Http\Resources\InvitationResource;
use Modules\Organizations\Http\Resources\OrganizationResource;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

final readonly class InvitationController
{
    public function __construct(private OrganizationService $organizations) {}

    /** Open invitations (pending or expired), newest first. */
    public function index(Request $request, Organization $organization): AnonymousResourceCollection
    {
        if (! Membership::of($request, $organization)->can(Permission::ManageMembers)) {
            throw new AccessDeniedHttpException('Your role in this organization cannot manage invitations.');
        }

        return InvitationResource::collection($organization->invitations()->with('inviter')->whereNull('accepted_at')->whereNull('revoked_at')->latest()->get());
    }

    /** Invites someone by email (owner and admins); they get a link valid for 7 days. */
    public function store(InvitationRequest $request, Organization $organization): JsonResponse
    {
        [$invitation] = $this->organizations->invite(Membership::of($request, $organization), $request->string('email')->toString(), Role::from($request->string('role')->toString()));

        return (new InvitationResource($invitation->load('inviter')))->response()->setStatusCode(201);
    }

    /** Sends a fresh link and restarts the 7 days. */
    public function resend(Request $request, Organization $organization, Invitation $invitation): InvitationResource
    {
        return new InvitationResource($this->organizations->resend(Membership::of($request, $organization), $this->of($organization, $invitation))->load('inviter'));
    }

    public function destroy(Request $request, Organization $organization, Invitation $invitation): Response
    {
        $this->organizations->revoke(Membership::of($request, $organization), $this->of($organization, $invitation));

        return response()->noContent();
    }

    /**
     * What an invitation link is for — shown before signing in, so it reveals only the organization, the role, the
     * invited email and whether it can still be used.
     */
    public function preview(string $token): JsonResponse
    {
        $invitation = $this->organizations->findByToken($token) ?? throw new NotFoundHttpException;

        return new JsonResponse(['data' => [
            'object' => 'invitation_preview',
            'organization' => $invitation->organization->name,
            'role' => $invitation->role->value,
            'email' => $invitation->email,
            'invited_by' => $invitation->inviter?->name,
            'status' => $invitation->status(),
            'expires_at' => $invitation->expires_at->toIso8601ZuluString(),
        ]]);
    }

    /** Joins the organization with the invited role and makes it the current one. */
    public function accept(Request $request, string $token): OrganizationResource
    {
        $user = $request->user();
        if (! $user instanceof User) {
            throw new \LogicException('Route requires a signed-in user.');
        }
        $member = $this->organizations->accept($user, $token);

        return new OrganizationResource($member->organization, $member);
    }

    private function of(Organization $organization, Invitation $invitation): Invitation
    {
        return $invitation->organization_id === $organization->id ? $invitation : throw new NotFoundHttpException;
    }
}
