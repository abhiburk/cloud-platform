<?php

declare(strict_types=1);

namespace Modules\Billing\Application;

use App\Models\User;
use Modules\Organizations\Domain\Member;
use Modules\Organizations\Domain\Permission;

/** Who hears about an organization's billing: members whose role covers the permission (owner and billing, mostly). */
final class BillingContacts
{
    /** @return list<User> */
    public static function of(string $organizationId, Permission $permission): array
    {
        return array_values(Member::query()->with('user')->where('organization_id', $organizationId)->get()
            ->filter(fn (Member $member): bool => $member->role->can($permission))
            ->map(fn (Member $member): User => $member->user)->all());
    }
}
