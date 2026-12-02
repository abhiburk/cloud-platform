<?php

declare(strict_types=1);

namespace Modules\Billing\Http\Controllers;

use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Modules\Billing\Application\OrganizationClosure;
use Modules\Organizations\Domain\Organization;
use Modules\Organizations\Domain\Permission;
use Modules\Organizations\Http\Membership;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/** Closing the organization: the owner only. What stands in the way, asking (with the name typed), and cancelling. */
final readonly class OrganizationClosureController
{
    public function __construct(private OrganizationClosure $closure) {}

    public function show(Request $request, Organization $organization): JsonResponse
    {
        $this->owner($request, $organization);

        return $this->answer($organization);
    }

    public function store(Request $request, Organization $organization): JsonResponse
    {
        $owner = $this->owner($request, $organization);
        $request->validate(['confirm_name' => ['required', 'string']]);
        if (trim($request->string('confirm_name')->toString()) !== $organization->name) {
            throw ValidationException::withMessages(['confirm_name' => "Type {$organization->name} exactly to confirm."]);
        }
        $this->closure->request($organization, $owner);

        return $this->answer($organization->refresh());
    }

    public function destroy(Request $request, Organization $organization): JsonResponse
    {
        $this->closure->cancel($organization, $this->owner($request, $organization));

        return $this->answer($organization->refresh());
    }

    /**
     * From the link in the owner's email (signed; valid until the closing date): cancels closing for the owner who asked,
     * whoever opens it, then opens the organization's settings. A link for a closing already cancelled or done changes nothing.
     */
    public function cancelFromEmail(Organization $organization): RedirectResponse
    {
        $owner = $organization->close_requested_by === null ? null : User::query()->find($organization->close_requested_by);
        if ($owner !== null && $organization->isClosing()) {
            $this->closure->cancel($organization, $owner);
        }

        return redirect('/organization/settings/close?'.http_build_query(['closing' => $organization->refresh()->isClosing() ? 'still' : 'cancelled']));
    }

    private function answer(Organization $organization): JsonResponse
    {
        $check = $this->closure->check($organization);

        return new JsonResponse(['data' => ['object' => 'organization_closure', 'grace_days' => OrganizationClosure::GRACE_DAYS,
            'closes_at' => $organization->isClosing() ? $organization->close_after?->toIso8601ZuluString() : null,
            'requested_at' => $organization->close_requested_at?->toIso8601ZuluString(), ...$check]]);
    }

    private function owner(Request $request, Organization $organization): User
    {
        $member = Membership::of($request, $organization);
        if (! $member->can(Permission::TransferOwnership)) {
            throw new AccessDeniedHttpException('Only the owner can close the organization.');
        }

        return $member->user;
    }
}
