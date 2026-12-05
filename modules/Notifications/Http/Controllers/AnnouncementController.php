<?php

declare(strict_types=1);

namespace Modules\Notifications\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Notifications\Application\Announcements;
use Modules\Notifications\Domain\Announcement;
use Modules\Organizations\Domain\Organization;
use Modules\Organizations\Http\Membership;

/** The announcements showing now for an organization (the portal's banner), docs/PLATFORM_SETTINGS_PLAN.md §7. */
final readonly class AnnouncementController
{
    public function __construct(private Announcements $announcements) {}

    public function index(Request $request, Organization $organization): JsonResponse
    {
        Membership::of($request, $organization);

        return new JsonResponse(['data' => $this->announcements->banners($organization->id)->map(static fn (Announcement $a): array => [
            'id' => $a->id,
            'version' => $a->version,
            /** maintenance, incident or info */
            'kind' => $a->kind,
            'kind_label' => $a->kindLabel(),
            'title' => $a->title,
            /** Sanitised HTML. */
            'message' => Announcements::html($a)->toHtml(),
            'starts_at' => $a->starts_at->toIso8601ZuluString(),
            'ends_at' => $a->ends_at->toIso8601ZuluString(),
            'in_progress' => now()->gte($a->starts_at),
            /** An incident in progress can't be dismissed. */
            'dismissible' => ! ($a->kind === 'incident' && now()->gte($a->starts_at)),
        ])->all()]);
    }
}
