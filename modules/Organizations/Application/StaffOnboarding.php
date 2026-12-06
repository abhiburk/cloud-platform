<?php

declare(strict_types=1);

namespace Modules\Organizations\Application;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Modules\Organizations\Domain\Organization;
use Modules\Organizations\Notifications\OrganizationSetUpForYou;
use Modules\Quotas\Application\Quotas;
use Modules\Quotas\Domain\QuotaTier;

/**
 * Staff set up an organization for a customer (sales-led, ADMIN_PLAN A2): its owner is the person with that email,
 * or a new account for them, emailed a link to choose a password. The organization is the same as one made at sign-up
 * (owner, default project, account number); its activity records the staff member.
 */
final readonly class StaffOnboarding
{
    public function __construct(private OrganizationService $organizations, private Quotas $quotas) {}

    /** @return array{organization: Organization, owner: User, new_user: bool} */
    public function create(string $organizationName, string $ownerName, string $ownerEmail, ?QuotaTier $tier = null): array
    {
        $email = mb_strtolower(trim($ownerEmail));
        [$organization, $owner, $new] = DB::transaction(function () use ($organizationName, $ownerName, $email, $tier): array {
            $owner = User::query()->where('email', $email)->first();
            $new = $owner === null;
            // A random password nobody knows: the person chooses theirs from the email (which also confirms the address).
            $owner ??= User::query()->forceCreate(['name' => trim($ownerName), 'email' => $email, 'password' => Str::password(40)]);
            $organization = $this->organizations->create($owner, trim($organizationName));
            if ($tier !== null) {
                $this->quotas->assignTier($organization->id, $tier);
            }

            return [$organization, $owner, $new];
        });
        $owner->notify(new OrganizationSetUpForYou($organization->name, $new ? Password::broker('users')->createToken($owner) : null));

        return ['organization' => $organization, 'owner' => $owner, 'new_user' => $new];
    }
}
