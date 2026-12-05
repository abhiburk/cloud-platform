<?php

declare(strict_types=1);

namespace Modules\Organizations\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Organizations\Domain\Activity;
use Modules\Organizations\Domain\Organization;
use Modules\Organizations\Domain\Permission;
use Modules\Organizations\Http\Membership;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/** Organization → Activity: who did what, newest first (owners and admins: those who manage members). */
final readonly class ActivityController
{
    public function index(Request $request, Organization $organization): JsonResponse
    {
        $member = Membership::of($request, $organization);
        if (! $member->can(Permission::ManageMembers)) {
            throw new AccessDeniedHttpException('Only owners and admins see the activity.');
        }
        $request->validate(['type' => ['nullable', 'string', 'max:40'], 'user' => ['nullable', 'uuid'], 'q' => ['nullable', 'string', 'max:100']]);
        $page = Activity::query()->where('organization_id', $organization->id)
            ->when($request->filled('type'), fn ($q) => $q->where('subject_type', $request->string('type')->toString()))
            ->when($request->filled('user'), fn ($q) => $q->where('user_id', $request->string('user')->toString()))
            ->when($request->filled('q'), fn ($q) => $q->where('subject_label', 'ilike', '%'.addcslashes($request->string('q')->toString(), '%_\\').'%'))
            ->orderByDesc('created_at')->orderByDesc('id')->cursorPaginate(50);

        return new JsonResponse([
            'data' => array_map(static fn (Activity $a): array => [
                'id' => $a->id,
                'at' => $a->created_at->toIso8601ZuluString(),
                /** user, token or staff (staff acting as a member, with the reason recorded by the admin) */
                'actor_type' => $a->actor_type,
                'actor' => $a->actor_name,
                /** created, changed or deleted */
                'action' => $a->action,
                'type' => $a->subject_type,
                'item' => $a->subject_label,
                /** attribute => [old, new]; both null when only the fact of a change is kept */
                'changes' => (object) $a->changes,
                'ip' => $a->ip,
            ], $page->items()),
            'next_cursor' => $page->nextCursor()?->encode(),
            /** Item types found, for the filter. */
            'types' => Activity::query()->where('organization_id', $organization->id)->distinct()->orderBy('subject_type')->pluck('subject_type'),
        ]);
    }
}
