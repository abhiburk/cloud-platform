<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Modules\Catalog\Domain\Region;
use Modules\Infrastructure\Domain\Connection;
use Modules\Infrastructure\Simulated\SimulatedCatalog;
use Modules\Notifications\Domain\Announcement;
use Modules\Site\Application\StatusPage;

/* The public status page (docs/PORTAL_IMPROVEMENTS.md §2). */

it('shows every region\'s state, what is under way and planned, never notices for named organizations', function (): void {
    CarbonImmutable::setTestNow('2026-12-10T10:00:00Z');
    app(SimulatedCatalog::class)->seed();
    importCatalog();
    $region = Region::query()->firstOrFail();
    $region->update(['is_enabled' => true]);
    $this->getJson('/api/v1/status')->assertOk()->assertJsonPath('data.state', 'operational')->assertJsonPath('data.text', 'All systems operational');

    Announcement::query()->create(['kind' => 'maintenance', 'title' => 'Network maintenance', 'message' => '<p>Short break.</p>', 'starts_at' => '2026-12-10T09:00:00Z',
        'ends_at' => '2026-12-10T11:00:00Z', 'show_from' => '2026-12-09T00:00:00Z', 'audience' => 'regions', 'region_ids' => [$region->id], 'status' => 'published']);
    Announcement::query()->create(['kind' => 'incident', 'title' => 'Secret customer issue', 'message' => '<p>x</p>', 'starts_at' => '2026-12-10T09:00:00Z',
        'ends_at' => '2026-12-10T11:00:00Z', 'show_from' => '2026-12-09T00:00:00Z', 'audience' => 'organizations', 'organization_ids' => [], 'status' => 'published']);
    Announcement::query()->create(['kind' => 'maintenance', 'title' => 'Storage upgrade', 'message' => '<p>y</p>', 'starts_at' => '2026-12-15T20:00:00Z',
        'ends_at' => '2026-12-15T22:00:00Z', 'show_from' => '2026-12-12T00:00:00Z', 'status' => 'published']);

    $status = $this->getJson('/api/v1/status')->assertOk()->json('data');
    expect($status['state'])->toBe('maintenance')
        ->and(collect($status['regions'])->firstWhere('code', $region->code)['state'])->toBe('maintenance')
        ->and(array_column($status['current'], 'title'))->toBe(['Network maintenance'])
        ->and($status['current'][0]['regions'])->toBe([$region->name])
        ->and(array_column($status['upcoming'], 'title'))->toBe(['Storage upgrade'])
        ->and(json_encode($status))->not->toContain('Secret customer issue');

    // A cloud the portal can't reach: its regions are degraded (running resources are fine).
    Connection::query()->whereKey($region->connection_id)->update(['status' => 'error']);
    StatusPage::forget();
    Announcement::query()->update(['status' => 'cancelled']);
    expect($this->getJson('/api/v1/status')->json('data.state'))->toBe('degraded');
});
