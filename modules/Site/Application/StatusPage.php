<?php

declare(strict_types=1);

namespace Modules\Site\Application;

use Illuminate\Support\Facades\Cache;
use Modules\Catalog\Domain\Region;
use Modules\Notifications\Application\Announcements;
use Modules\Notifications\Domain\Announcement;

/**
 * The public status page (docs/PORTAL_IMPROVEMENTS.md §2): each region's state from cloud health and the announcements
 * staff publish, what is under way, what is coming, and the last 14 days. Only announcements for everyone or for
 * regions (never ones for named organizations). Cached a minute.
 */
final readonly class StatusPage
{
    private const array RANK = ['operational' => 0, 'maintenance' => 1, 'degraded' => 2, 'incident' => 3];

    private const array TEXT = ['operational' => 'All systems operational', 'maintenance' => 'Maintenance in progress',
        'degraded' => 'Some services are degraded', 'incident' => 'Incident in progress'];

    /** @return array<string, mixed> */
    public function get(): array
    {
        /** @var array<string, mixed> */
        return Cache::remember('status-page', 60, fn (): array => $this->build());
    }

    public static function forget(): void
    {
        Cache::forget('status-page');
    }

    /** @return array<string, mixed> */
    private function build(): array
    {
        $now = now();
        $public = Announcement::query()->whereIn('audience', ['all', 'regions'])->where('status', 'published');
        $current = (clone $public)->where('starts_at', '<=', $now)->where('ends_at', '>', $now)->orderBy('starts_at')->get();
        $regions = Region::query()->with('connection')->where('is_enabled', true)->whereNull('missing_at')->orderBy('sort')->orderBy('name')->get();

        $rows = [];
        foreach ($regions as $region) {
            $state = $region->connection?->status === 'error' ? 'degraded' : 'operational';
            $text = $state === 'degraded' ? 'Creating and changing resources is unavailable; running resources are not affected.' : 'Operational';
            foreach ($current as $a) {
                if ($a->audience === 'all' || in_array($region->id, $a->region_ids, true)) {
                    $kind = $a->kind === 'incident' ? 'incident' : ($a->kind === 'maintenance' ? 'maintenance' : null);
                    if ($kind !== null && self::RANK[$kind] > self::RANK[$state]) {
                        [$state, $text] = [$kind, $a->title];
                    }
                }
            }
            $rows[] = ['code' => $region->code, 'name' => $region->name, 'location' => $region->location, 'country_code' => $region->country_code, 'state' => $state, 'text' => $text];
        }
        $overall = array_reduce($rows, static fn (string $worst, array $r): string => self::RANK[$r['state']] > self::RANK[$worst] ? $r['state'] : $worst, 'operational');
        foreach ($current as $a) {   // a notice for everyone counts even without regions
            $kind = $a->kind === 'incident' ? 'incident' : ($a->kind === 'maintenance' ? 'maintenance' : 'operational');
            $overall = self::RANK[$kind] > self::RANK[$overall] ? $kind : $overall;
        }
        $names = $regions->pluck('name', 'id')->all();
        $item = static fn (Announcement $a): array => ['id' => $a->id, 'kind' => $a->kind, 'kind_label' => $a->kindLabel(), 'title' => $a->title,
            'message' => Announcements::html($a)->toHtml(), 'starts_at' => $a->starts_at->toIso8601ZuluString(), 'ends_at' => $a->ends_at->toIso8601ZuluString(),
            'regions' => $a->audience === 'all' ? [] : array_values(array_filter(array_map(static fn (string $id): ?string => $names[$id] ?? null, $a->region_ids)))];

        return [
            'object' => 'status',
            'state' => $overall,
            'text' => self::TEXT[$overall],
            'regions' => $rows,
            'current' => $current->map($item)->all(),
            'upcoming' => (clone $public)->where('starts_at', '>', $now)->where('starts_at', '<', $now->copy()->addDays(30))->orderBy('starts_at')->get()->map($item)->all(),
            'recent' => (clone $public)->where('ends_at', '<=', $now)->where('ends_at', '>', $now->copy()->subDays(14))->where('kind', '!=', 'info')->orderByDesc('ends_at')->get()->map($item)->all(),
            'updated_at' => $now->toIso8601ZuluString(),
        ];
    }
}
