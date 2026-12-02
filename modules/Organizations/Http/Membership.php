<?php

declare(strict_types=1);

namespace Modules\Organizations\Http;

use App\Models\PersonalAccessToken;
use App\Models\User;
use Illuminate\Http\Request;
use Modules\Organizations\Domain\Member;
use Modules\Organizations\Domain\Organization;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The signed-in user's membership of an organization. Not a member: 404, so other organizations cannot be probed. With
 * an API token, only the token's own organization, and only what its abilities allow.
 */
final class Membership
{
    public static function of(Request $request, Organization $organization): Member
    {
        $user = $request->user();
        $member = $user instanceof User ? $organization->memberFor($user) : null;
        $token = $user instanceof User ? $user->currentAccessToken() : null;
        if ($member !== null && $token instanceof PersonalAccessToken) {
            if ($token->organization_id !== $organization->id) {
                throw new NotFoundHttpException;
            }
            $member->tokenAbilities = array_values(array_filter((array) $token->abilities, 'is_string'));
        }

        return $member ?? throw new NotFoundHttpException;
    }
}
