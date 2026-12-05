<?php

declare(strict_types=1);

namespace Modules\Notifications\Application;

use App\Models\User;
use Modules\Notifications\Domain\Category;
use Modules\Organizations\Domain\Member;

/**
 * Who gets what. Per organization (stored on the membership): resources, billing alerts and team, by email and in the
 * inbox, on unless turned off. Security: always both. Product news: email only, off unless the person opts in (stored
 * on the user, as it isn't about one organization).
 */
final readonly class Preferences
{
    /** @return array<string, array{email: bool, portal: bool}> category → channels, for one member */
    public function forMember(Member $member): array
    {
        $saved = $member->notification_preferences ?? [];
        $out = [];
        foreach (Category::cases() as $category) {
            if ($category->perOrganization()) {
                $out[$category->value] = ['email' => (bool) ($saved[$category->value]['email'] ?? true), 'portal' => (bool) ($saved[$category->value]['portal'] ?? true)];
            }
        }

        return $out;
    }

    /** @param  array<string, array{email?: bool, portal?: bool}>  $changes */
    public function update(Member $member, array $changes): void
    {
        $current = $this->forMember($member);
        foreach ($changes as $category => $channels) {
            if (isset($current[$category])) {
                $current[$category] = [...$current[$category], ...array_map('boolval', array_intersect_key($channels, ['email' => 1, 'portal' => 1]))];
            }
        }
        $member->forceFill(['notification_preferences' => $current])->save();
    }

    public function productNews(User $user): bool
    {
        return (bool) ($user->preferences['product_news'] ?? false);
    }

    /** @return list<string> Laravel channels ('database', 'mail') for this person and message */
    public function channels(User $user, Category $category, ?string $organizationId): array
    {
        if ($category === Category::Security || $category === Category::Service) {
            return ['database', 'mail'];   // always on
        }
        if ($category === Category::Product) {
            return $this->productNews($user) ? ['mail'] : [];
        }
        $member = $organizationId === null ? null : Member::query()->where('organization_id', $organizationId)->where('user_id', $user->id)->first();
        if ($member === null) {
            return [];   // not (or no longer) in that organization
        }
        $mine = $this->forMember($member)[$category->value];

        return array_values(array_filter([$mine['portal'] ? 'database' : null, $mine['email'] ? 'mail' : null]));
    }
}
