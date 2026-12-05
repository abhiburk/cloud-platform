<?php

declare(strict_types=1);

use App\Filament\Resources\Announcements\Pages\ManageAnnouncements;
use App\Models\Staff;
use App\Models\StaffRole;
use App\Models\User;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Modules\Catalog\Domain\Image;
use Modules\Catalog\Domain\Region;
use Modules\Catalog\Domain\Size;
use Modules\Infrastructure\Simulated\SimulatedCatalog;
use Modules\Notifications\Application\Announcements;
use Modules\Notifications\Domain\Announcement;
use Modules\Notifications\Messages\PortalMessage;
use Modules\Organizations\Application\OrganizationService;

/* Announcements (docs/PLATFORM_SETTINGS_PLAN.md §7): maintenance, incidents and news for customers. */

beforeEach(function (): void {
    CarbonImmutable::setTestNow('2026-12-10T10:00:00Z');
    Notification::fake();
    $this->asha = User::factory()->create(['name' => 'Asha', 'timezone' => 'Asia/Kolkata'])->fresh();
    $this->globex = app(OrganizationService::class)->create($this->asha, 'Globex');
    $this->ravi = User::factory()->create(['name' => 'Ravi'])->fresh();
    $this->initech = app(OrganizationService::class)->create($this->ravi, 'Initech');
});

function staffMember(StaffRole $role): Staff
{
    $staff = Staff::query()->create(['name' => ucfirst($role->value), 'email' => "{$role->value}-ann@jeev.cloud", 'password' => 'a long staff password', 'is_active' => true, 'role' => $role]);
    test()->actingAs($staff, 'staff');
    Filament::setCurrentPanel(Filament::getPanel('admin'));

    return $staff;
}

function maintenance(array $overrides = []): Announcement
{
    return Announcement::query()->create(['kind' => 'maintenance', 'title' => 'Network maintenance', 'message' => '<p>The console may be <strong>unavailable</strong>.</p>',
        'starts_at' => '2026-12-12T20:30:00Z', 'ends_at' => '2026-12-12T22:30:00Z', 'show_from' => '2026-12-09T00:00:00Z', 'remind_hours' => 24, ...$overrides]);
}

it('is written as a draft, then published to everyone: inbox and email, whatever their email settings', function (): void {
    staffMember(StaffRole::Admin);
    DB::table('organization_members')->where('user_id', $this->asha->id)->update(['notification_preferences' => json_encode(['resources' => ['email' => false, 'portal' => false]])]);
    Livewire::test(ManageAnnouncements::class)->callAction('create', data: ['kind' => 'maintenance', 'title' => 'Network maintenance', 'message' => '<p>Short break.</p>',
        'starts_at' => '2026-12-12 20:30', 'ends_at' => '2026-12-12 22:30', 'show_from' => '2026-12-09 00:00', 'audience' => 'all', 'banner' => true, 'inbox' => true, 'email' => true, 'remind_hours' => 24])
        ->assertHasNoActionErrors();
    $announcement = Announcement::query()->sole();
    expect($announcement->status)->toBe('draft');
    Notification::assertNothingSent();

    Livewire::test(ManageAnnouncements::class)->callTableAction('publish', $announcement);
    Notification::assertSentTo($this->asha, PortalMessage::class, fn (PortalMessage $m): bool => $m->channels === ['database', 'mail'] && $m->title === 'Planned maintenance: Network maintenance'
        && str_contains($m->body, 'Sun, 13 Dec 2026, 02:00 – 04:00 IST'));   // her own time zone
    Notification::assertSentTo($this->ravi, PortalMessage::class);
    $mail = Notification::sent($this->asha, PortalMessage::class)->first()->toMail($this->asha);
    expect($mail->subject)->toBe('Planned maintenance: Network maintenance')->and((string) $mail->render())->toContain('Short break.')->toContain('02:00 – 04:00 IST');

    // The scheduler finds nothing more to send; the reminder goes once, a day before.
    expect(app(Announcements::class)->run())->toBe(0);
    CarbonImmutable::setTestNow('2026-12-11T21:00:00Z');
    expect(app(Announcements::class)->run())->toBe(2)->and(app(Announcements::class)->run())->toBe(0);
});

it('reaches only the organizations chosen, or those with resources in the regions chosen', function (): void {
    app(SimulatedCatalog::class)->seed();
    importCatalog();
    $mumbai = Region::query()->firstOrFail();
    DB::table('machines')->insert(['id' => (string) Str::uuid7(), 'organization_id' => $this->initech->id, 'project_id' => DB::table('projects')->where('organization_id', $this->initech->id)->value('id'),
        'name' => 'web-01', 'region_id' => $mumbai->id, 'image_id' => Image::query()->value('id'), 'size_id' => Size::query()->value('id'), 'cpu' => 1, 'memory_mb' => 1024,
        'status' => 'running', 'billing_cycle' => 'hourly', 'price_reference' => json_encode(['offering' => 'x']), 'created_at' => now(), 'updated_at' => now()]);

    $byRegion = maintenance(['audience' => 'regions', 'region_ids' => [$mumbai->id]]);
    expect(app(Announcements::class)->recipients($byRegion)->pluck('name')->all())->toBe(['Ravi']);
    $byOrg = maintenance(['audience' => 'organizations', 'organization_ids' => [$this->globex->id]]);
    expect(app(Announcements::class)->recipients($byOrg)->pluck('name')->all())->toBe(['Asha']);

    app(Announcements::class)->publish($byOrg);
    $this->actingAs($this->asha, 'sanctum')->getJson("/api/v1/organizations/{$this->globex->id}/announcements")->assertOk()->assertJsonPath('data.0.title', 'Network maintenance')
        ->assertJsonPath('data.0.dismissible', true)->assertJsonPath('data.0.message', '<p>The console may be <strong>unavailable</strong>.</p>');
    $this->actingAs($this->ravi, 'sanctum')->getJson("/api/v1/organizations/{$this->initech->id}/announcements")->assertOk()->assertJsonCount(0, 'data');
    $this->actingAs($this->ravi, 'sanctum')->getJson("/api/v1/organizations/{$this->globex->id}/announcements")->assertNotFound();   // not a member: not shown it exists
});

it('tells everyone it reached when a published one changes or is cancelled; an incident in progress stays on the page', function (): void {
    staffMember(StaffRole::Operations);
    $announcement = maintenance(['message' => '<p>Short break.</p><script>alert(1)</script>']);
    app(Announcements::class)->publish($announcement);
    Livewire::test(ManageAnnouncements::class)->callTableAction('edit', $announcement, data: ['starts_at' => '2026-12-13 20:30', 'ends_at' => '2026-12-13 22:30', 'notify_change' => true])
        ->assertHasNoTableActionErrors();
    expect($announcement->refresh()->version)->toBe(2);
    Notification::assertSentTo($this->asha, PortalMessage::class, fn (PortalMessage $m): bool => $m->title === 'Updated: Network maintenance');

    Livewire::test(ManageAnnouncements::class)->callTableAction('cancel', $announcement);
    Notification::assertSentTo($this->ravi, PortalMessage::class, fn (PortalMessage $m): bool => $m->title === 'Cancelled: Network maintenance');
    expect(Announcements::html($announcement)->toHtml())->not->toContain('<script>');

    $incident = maintenance(['kind' => 'incident', 'title' => 'Volumes slow', 'starts_at' => '2026-12-10T09:00:00Z', 'ends_at' => '2026-12-10T12:00:00Z', 'show_from' => '2026-12-10T09:00:00Z']);
    app(Announcements::class)->publish($incident);
    $this->actingAs($this->asha, 'sanctum')->getJson("/api/v1/organizations/{$this->globex->id}/announcements")->assertJsonPath('data.0.title', 'Volumes slow')
        ->assertJsonPath('data.0.in_progress', true)->assertJsonPath('data.0.dismissible', false);
});

it('lets support draft but not publish; finance doesn\'t see it', function (): void {
    staffMember(StaffRole::Support);
    $draft = maintenance();
    Livewire::test(ManageAnnouncements::class)->assertTableActionHidden('publish', $draft)->assertTableActionVisible('edit', $draft);
    $this->flushSession();
    staffMember(StaffRole::Finance);
    $this->get('/admin/announcements')->assertForbidden();
});
