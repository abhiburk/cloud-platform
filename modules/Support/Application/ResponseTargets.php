<?php

declare(strict_types=1);

namespace Modules\Support\Application;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Modules\Marketplace\Domain\ServiceSubscription;
use Modules\Support\Domain\Ticket;

/**
 * Response targets (docs/SUPPORT.md §3): the organization's support plan (an active support service) picks the
 * targets, else the standard ones; the ticket's priority picks the time; it counts in support hours unless the plan
 * answers around the clock. A customer message starts the clock; staff's answer stops it.
 */
final class ResponseTargets
{
    /** @return array{plan: string, minutes: array{low: int, normal: int, high: int, urgent: int}, around_the_clock: bool} */
    public function for(string $organizationId): array
    {
        $subscription = ServiceSubscription::query()->with('extra')->where('organization_id', $organizationId)->where('service_group', 'support')
            ->where('status', 'active')->first();
        $row = $subscription === null ? null : DB::table('support_targets')->where('extra_id', $subscription->extra_id)->first();
        $row ??= DB::table('support_targets')->whereNull('extra_id')->first();
        $plan = $subscription !== null && $row !== null && $row->extra_id !== null ? $subscription->name : 'Standard support';
        $normal = (int) ($row->normal_minutes ?? 24 * 60);

        return ['plan' => $plan, 'minutes' => ['low' => $normal, 'normal' => $normal, 'high' => (int) ($row->high_minutes ?? $normal), 'urgent' => (int) ($row->urgent_minutes ?? $normal)],
            'around_the_clock' => (bool) ($row->around_the_clock ?? false)];
    }

    /** The customer wrote (or the ticket became ours again): when staff should answer. */
    public function start(Ticket $ticket, ?CarbonImmutable $from = null): void
    {
        $target = $this->for($ticket->organization_id);
        $minutes = $target['minutes'][$ticket->priority];
        // A new clock: staff will be told again when it is due soon or overdue.
        $ticket->forceFill(['respond_by' => $this->due($from ?? CarbonImmutable::now(), $minutes, $target['around_the_clock']), 'target_plan' => $target['plan'],
            'due_soon_noticed_at' => null, 'overdue_noticed_at' => null,
            'target_minutes' => $minutes, 'target_around_the_clock' => $target['around_the_clock']]);
    }

    /** Staff answered (or the ticket is no longer ours): the clock stops. */
    public function stop(Ticket $ticket): void
    {
        $ticket->forceFill(['respond_by' => null]);
    }

    /** `$minutes` after `$from`, counting only support hours unless around the clock. */
    public function due(CarbonImmutable $from, int $minutes, bool $aroundTheClock): CarbonImmutable
    {
        if ($aroundTheClock) {
            return $from->addMinutes($minutes);
        }
        $hours = self::hours();
        $at = $from->setTimezone($hours['timezone']);
        $left = $minutes;
        // Walk day by day through open hours (at most a year, so a misconfiguration can't loop forever).
        for ($day = 0; $day < 366 && $left > 0; $day++) {
            $open = $at->setTimeFromTimeString($hours['opens_at']);
            $close = $at->setTimeFromTimeString($hours['closes_at']);
            if (in_array($at->dayOfWeekIso, $hours['open_days'], true) && $at->lessThan($close)) {
                $start = $at->greaterThan($open) ? $at : $open;
                $available = (int) $start->diffInMinutes($close);
                if ($left <= $available) {
                    return $start->addMinutes($left)->utc();
                }
                $left -= $available;
            }
            $at = $at->addDay()->startOfDay();
        }

        return $at->utc();
    }

    /** @return array{timezone: string, open_days: list<int>, opens_at: string, closes_at: string} */
    public static function hours(): array
    {
        $row = DB::table('support_settings')->where('id', 1)->first();
        $days = $row !== null && is_string($row->open_days ?? null) ? json_decode($row->open_days, true) : null;

        return ['timezone' => (string) ($row->timezone ?? config('app.timezone')), 'open_days' => is_array($days) && $days !== [] ? array_values(array_map('intval', $days)) : [1, 2, 3, 4, 5],
            'opens_at' => (string) ($row->opens_at ?? '09:00'), 'closes_at' => (string) ($row->closes_at ?? '18:00')];
    }

    /** "4 business hours", "1 hour", "30 minutes" for customers. */
    public static function describe(int $minutes, bool $aroundTheClock): string
    {
        if ($minutes % 60 !== 0) {
            return "{$minutes} minutes";
        }
        $hours = intdiv($minutes, 60);

        return $hours.($aroundTheClock ? '' : ' business').($hours === 1 ? ' hour' : ' hours');
    }
}
