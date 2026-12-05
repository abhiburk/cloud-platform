<?php

declare(strict_types=1);

namespace Modules\Notifications\Http\Controllers;

use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Notifications\Application\Preferences;
use Modules\Notifications\Domain\Category;
use Modules\Notifications\Http\Requests\NotificationPreferencesRequest;
use Modules\Organizations\Domain\Member;
use Modules\Organizations\Domain\Organization;
use Modules\Organizations\Http\Membership;

/**
 * The signed-in member's notification settings for one organization, with every category described (security and
 * product news are the person's own: shown, set elsewhere).
 */
final readonly class NotificationPreferenceController
{
    public function __construct(private Preferences $preferences) {}

    public function show(Request $request, Organization $organization): JsonResponse
    {
        return $this->answer($request, Membership::of($request, $organization));
    }

    public function update(NotificationPreferencesRequest $request, Organization $organization): JsonResponse
    {
        $member = Membership::of($request, $organization);
        /** @var array<string, array{email?: bool, portal?: bool}> $changes */
        $changes = $request->validated('preferences');
        $this->preferences->update($member, $changes);

        return $this->answer($request, $member->refresh());
    }

    private function answer(Request $request, Member $member): JsonResponse
    {
        $user = $request->user();
        $mine = $this->preferences->forMember($member);

        return new JsonResponse(['data' => array_map(fn (Category $c): array => [
            'category' => $c->value, 'label' => $c->label(), 'description' => $c->description(),
            'email' => $c === Category::Security || $c === Category::Service || ($c === Category::Product ? ($user instanceof User && $this->preferences->productNews($user)) : $mine[$c->value]['email']),
            'portal' => match ($c) {
                Category::Security, Category::Service => true, Category::Product => false, default => $mine[$c->value]['portal']
            },
            // Security can't be turned off; product news is email only, set on the profile (it isn't per organization).
            'locked' => $c === Category::Security || $c === Category::Service, 'portal_available' => $c !== Category::Product, 'per_organization' => $c->perOrganization(),
        ], Category::cases())]);
    }
}
