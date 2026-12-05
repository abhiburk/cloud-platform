<?php

declare(strict_types=1);

namespace Modules\Notifications\Application;

use App\Models\User;
use Filament\Forms\Components\RichEditor\RichContentRenderer;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\HtmlString;
use Modules\Notifications\Domain\Announcement;
use Modules\Notifications\Domain\Category;
use Modules\Notifications\Messages\PortalMessage;
use Modules\Organizations\Domain\Member;

/**
 * Sends announcements (docs/PLATFORM_SETTINGS_PLAN.md §7) to the people they concern: members of every organization,
 * of those with resources in chosen regions, or of chosen organizations. Each person gets each step once
 * (announcement_deliveries): published, a reminder before it starts, updated when a published one changes, cancelled.
 * These are service notices: email preferences don't turn them off. Times are shown in each person's time zone.
 */
final readonly class Announcements
{
    /** Resources whose region puts an organization in a region's audience (their gone states don't count). */
    private const array REGION_RESOURCES = ['machines' => ['destroyed', 'failed'], 'volumes' => ['deleted', 'failed'], 'networks' => ['deleted', 'failed'], 'vpcs' => ['deleted', 'failed']];

    public function publish(Announcement $announcement): void
    {
        $announcement->forceFill(['status' => 'published', 'published_at' => now()])->save();
        $this->deliver($announcement, 'published');
    }

    /** A published one changed (times or words): everyone it reached hears the new details. */
    public function changed(Announcement $announcement): void
    {
        $announcement->forceFill(['version' => $announcement->version + 1])->save();
        $this->deliver($announcement, 'updated:'.$announcement->version);
    }

    public function cancel(Announcement $announcement): void
    {
        $wasLive = $announcement->status === 'published' && now()->lt($announcement->ends_at);
        $announcement->forceFill(['status' => 'cancelled', 'cancelled_at' => now()])->save();
        if ($wasLive) {
            $this->deliver($announcement, 'cancelled');
        }
    }

    /** The scheduler's pass: finishes interrupted sends and sends reminders that are due. @return int emails/inbox entries sent */
    public function run(): int
    {
        $sent = 0;
        foreach (Announcement::query()->where('status', 'published')->where('ends_at', '>', now())->get() as $announcement) {
            $sent += $this->deliver($announcement, 'published');
            $remindAt = $announcement->remind_hours === null ? null : $announcement->starts_at->subHours($announcement->remind_hours);
            if ($remindAt !== null && now()->gte($remindAt) && now()->lt($announcement->starts_at) && ($announcement->published_at === null || $announcement->published_at->lt($remindAt))) {
                $sent += $this->deliver($announcement, 'reminder');
            }
        }

        return $sent;
    }

    /** @return Builder<User> the people an announcement concerns (verified, in a matching organization) */
    public function recipients(Announcement $announcement): Builder
    {
        $members = Member::query()->select('user_id');
        if ($announcement->audience === 'organizations') {
            $members->whereIn('organization_id', $announcement->organization_ids);
        } elseif ($announcement->audience === 'regions') {
            $members->whereIn('organization_id', $this->organizationsIn($announcement->region_ids));
        }

        return User::query()->whereIn('id', $members)->whereNotNull('email_verified_at');
    }

    /** @return Collection<int, Announcement> banners showing now for this organization */
    public function banners(?string $organizationId): Collection
    {
        return Announcement::query()->where('status', 'published')->where('banner', true)->where('show_from', '<=', now())->where('ends_at', '>', now())
            ->orderBy('starts_at')->get()->filter(fn (Announcement $a): bool => $this->concerns($a, $organizationId))->values();
    }

    public function concerns(Announcement $announcement, ?string $organizationId): bool
    {
        return match ($announcement->audience) {
            'all' => true,
            'organizations' => $organizationId !== null && in_array($organizationId, $announcement->organization_ids, true),
            default => $organizationId !== null && in_array($organizationId, $this->organizationsIn($announcement->region_ids), true),
        };
    }

    /** "Sat, 12 Dec 2026, 02:00 – 04:00 IST" in the person's time zone. */
    public static function window(Announcement $announcement, ?string $timezone): string
    {
        $tz = $timezone !== null && $timezone !== '' ? $timezone : 'UTC';
        $start = $announcement->starts_at->setTimezone($tz);
        $end = $announcement->ends_at->setTimezone($tz);

        return $start->format('D, j M Y, H:i').' – '.($start->isSameDay($end) ? $end->format('H:i') : $end->format('D, j M Y, H:i')).' '.$end->format('T');
    }

    /** The message as safe HTML (staff's rich text, sanitised). */
    public static function html(Announcement $announcement): HtmlString
    {
        return new HtmlString(RichContentRenderer::make($announcement->message)->toHtml());
    }

    /** One step to everyone it concerns who hasn't had it: an inbox entry and/or an email. @return int people reached */
    public function deliver(Announcement $announcement, string $step): int
    {
        $channels = array_values(array_filter([$announcement->inbox ? 'database' : null, $announcement->email ? 'mail' : null]));
        if ($channels === []) {
            return 0;
        }
        $sent = 0;
        $this->recipients($announcement)->orderBy('id')->chunkById(200, function (Collection $users) use ($announcement, $step, $channels, &$sent): void {
            foreach ($users as $user) {
                // Claimed first: a second run (or a crash and retry) never sends the same step twice.
                if (DB::table('announcement_deliveries')->insertOrIgnore(['announcement_id' => $announcement->id, 'user_id' => $user->id, 'step' => $step, 'sent_at' => now()]) !== 1) {
                    continue;
                }
                $message = $this->message($announcement, $step, $user);
                $message->channels = $channels;
                Notification::send($user, $message);
                if (in_array('mail', $channels, true)) {
                    app(ChannelMessages::class)->forUser($user, $message);   // a maintenance SMS, where staff wrote one
                }
                $sent++;
            }
        });

        return $sent;
    }

    private function message(Announcement $announcement, string $step, User $user): PortalMessage
    {
        $when = self::window($announcement, $user->timezone);
        $kind = str_starts_with($step, 'updated') ? 'updated' : $step;
        $title = match ($kind) {
            'reminder' => "Reminder: {$announcement->title}",
            'updated' => "Updated: {$announcement->title}",
            'cancelled' => "Cancelled: {$announcement->title}",
            default => "{$announcement->kindLabel()}: {$announcement->title}",
        };
        $text = trim(html_entity_decode(strip_tags((string) preg_replace('#</p>#', ' ', $announcement->message))));
        $body = $kind === 'cancelled' ? "{$announcement->title} ({$when}) is cancelled." : "{$when}. ".mb_strimwidth($text, 0, 300, '…');

        return new PortalMessage(Category::Service, $title, $body, '/', $announcement->kind === 'incident' ? 'danger' : ($kind === 'cancelled' ? 'success' : 'warning'),
            template: 'announcement.'.$kind, vars: ['title' => $announcement->title, 'kind' => $announcement->kindLabel(), 'kind_lower' => mb_strtolower($announcement->kindLabel()),
                'when' => $when, 'message' => self::html($announcement)]);
    }

    /**
     * @param  list<string>  $regionIds
     * @return list<string> organizations with a resource in one of them
     */
    private function organizationsIn(array $regionIds): array
    {
        if ($regionIds === []) {
            return [];
        }
        $ids = [];
        foreach (self::REGION_RESOURCES as $table => $gone) {
            $ids = [...$ids, ...DB::table($table)->whereIn('region_id', $regionIds)->whereNotIn('status', $gone)->distinct()->pluck('organization_id')->map(static fn (mixed $v): string => (string) $v)->all()];
        }

        return array_values(array_unique($ids));
    }
}
