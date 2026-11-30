<?php

declare(strict_types=1);

namespace Modules\Organizations\Http;

use App\Models\User;
use Illuminate\Http\Request;
use Modules\Organizations\Domain\Member;
use Modules\Organizations\Domain\Organization;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** The signed-in user's membership of an organization. Not a member: 404, so other organizations cannot be probed. */
final class Membership
{
    public static function of(Request $request, Organization $organization): Member
    {
        $user = $request->user();
        $member = $user instanceof User ? $organization->memberFor($user) : null;

        return $member ?? throw new NotFoundHttpException;
    }
}
