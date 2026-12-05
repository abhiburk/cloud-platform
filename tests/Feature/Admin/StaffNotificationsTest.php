<?php

declare(strict_types=1);

use App\Filament\Widgets\NeedsAttention;
use App\Models\Staff;
use App\Models\StaffRole;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Modules\Notifications\Domain\Announcement;
use Modules\Organizations\Application\OrganizationService;
use Modules\Quotas\Domain\QuotaRequest;

/* Staff hear about new work in the admin's bell, and the dashboard lists what needs them (as in CloudBill's admin). */

it('notifies the staff whose role sees it of new work since the last check, never of history', function (): void {
    Cache::flush();
    CarbonImmutable::setTestNow('2026-12-10T10:00:00Z');
    $make = static fn (StaffRole $role): Staff => Staff::query()->create(['name' => ucfirst($role->value), 'email' => "{$role->value}-bell@jeev.cloud",
        'password' => 'a long staff password', 'is_active' => true, 'role' => $role]);
    [$admin, $support, $operations] = [$make(StaffRole::Admin), $make(StaffRole::Support), $make(StaffRole::Operations)];
    $owner = User::factory()->create()->fresh();
    $org = app(OrganizationService::class)->create($owner, 'Globex');
    $old = QuotaRequest::query()->forceCreate(['id' => (string) Str::uuid7(), 'organization_id' => $org->id, 'resource' => 'vcpus', 'requested_limit' => 32, 'reason' => 'Before']);

    $this->artisan('platform:admin:notify')->assertSuccessful();   // first run: the starting point only
    expect($admin->notifications()->count())->toBe(0);

    CarbonImmutable::setTestNow('2026-12-10T10:05:00Z');
    QuotaRequest::query()->whereKey($old->id)->update(['status' => 'declined']);
    QuotaRequest::query()->forceCreate(['id' => (string) Str::uuid7(), 'organization_id' => $org->id, 'resource' => 'volumes', 'requested_limit' => 20, 'reason' => 'Growing']);
    $this->artisan('platform:admin:notify')->assertSuccessful();
    expect($admin->notifications()->sole()->data['title'])->toBe('1 quota request')
        ->and($support->notifications()->count())->toBe(1)->and($operations->notifications()->count())->toBe(1);

    $this->artisan('platform:admin:notify')->assertSuccessful();   // nothing new since
    expect($admin->notifications()->count())->toBe(1);
});

it('lists announcements under way on the dashboard', function (): void {
    CarbonImmutable::setTestNow('2026-12-10T10:00:00Z');
    $this->actingAs(Staff::query()->create(['name' => 'Asha', 'email' => 'asha-dash@jeev.cloud', 'password' => 'a long staff password', 'is_active' => true]), 'staff');
    Announcement::query()->create(['kind' => 'incident', 'title' => 'Volumes slow', 'message' => '<p>x</p>', 'starts_at' => '2026-12-10T09:00:00Z', 'ends_at' => '2026-12-10T12:00:00Z',
        'show_from' => '2026-12-10T09:00:00Z', 'status' => 'published']);
    expect(collect((new NeedsAttention)->items())->firstWhere('label', 'Announcements under way')['count'] ?? 0)->toBe(1);
});
