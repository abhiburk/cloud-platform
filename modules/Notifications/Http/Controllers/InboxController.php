<?php

declare(strict_types=1);

namespace Modules\Notifications\Http\Controllers;

use App\Http\FilteredPage;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Notifications\DatabaseNotification;
use Modules\Notifications\Domain\InboxNotification;
use Modules\Notifications\Http\Requests\InboxRequest;
use Modules\Organizations\Domain\Member;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The signed-in person's inbox: one organization's notifications plus their own (security), newest first, ten a page;
 * read one, read all, and the unread count for the bell.
 */
final class InboxController
{
    public function index(InboxRequest $request): JsonResponse
    {
        $page = FilteredPage::of($request, $this->inbox($request), ['unread' => fn (Builder $q) => $q->whereNull('read_at')]);

        return new JsonResponse(['data' => array_values($page->items->map(fn (DatabaseNotification $n): array => self::json($n))->all()), 'meta' => $page->meta]);
    }

    public function unreadCount(InboxRequest $request): JsonResponse
    {
        return new JsonResponse(['data' => ['unread' => $this->inbox($request)->whereNull('read_at')->count()]]);
    }

    public function read(Request $request, string $notification): JsonResponse
    {
        $found = self::user($request)->notifications()->whereKey($notification)->first() ?? throw new NotFoundHttpException;
        $found->markAsRead();

        return new JsonResponse(['data' => self::json($found)]);
    }

    public function readAll(InboxRequest $request): JsonResponse
    {
        $count = $this->inbox($request)->whereNull('read_at')->update(['read_at' => now()]);

        return new JsonResponse(['data' => ['marked' => $count]]);
    }

    /** @return Builder<InboxNotification> */
    private function inbox(InboxRequest $request): Builder
    {
        $user = self::user($request);
        $organization = $request->validated('organization_id');
        // Only an organization the person belongs to; otherwise just their own notices.
        if (is_string($organization) && ! Member::query()->where('organization_id', $organization)->where('user_id', $user->id)->exists()) {
            $organization = null;
        }

        return InboxNotification::query()->whereMorphedTo('notifiable', $user)->latest()
            ->where(fn (Builder $q) => $q->whereNull('data->organization_id')->when(is_string($organization), fn (Builder $q) => $q->orWhere('data->organization_id', $organization)));
    }

    /** @return array<string, mixed> */
    private static function json(DatabaseNotification $n): array
    {
        /** @var array<string, mixed> $data */
        $data = $n->getAttribute('data');
        /** @var CarbonInterface|null $readAt */
        $readAt = $n->getAttribute('read_at');
        /** @var CarbonInterface $createdAt */
        $createdAt = $n->getAttribute('created_at');

        return ['object' => 'notification', 'id' => $n->id, 'category' => $data['category'] ?? null, 'title' => $data['title'] ?? '', 'body' => $data['body'] ?? '',
            'link' => $data['link'] ?? null, 'level' => $data['level'] ?? 'info', 'organization_id' => $data['organization_id'] ?? null,
            'read_at' => $readAt?->toIso8601ZuluString(), 'created_at' => $createdAt->toIso8601ZuluString()];
    }

    private static function user(Request $request): User
    {
        $user = $request->user();

        return $user instanceof User ? $user : throw new NotFoundHttpException;
    }
}
