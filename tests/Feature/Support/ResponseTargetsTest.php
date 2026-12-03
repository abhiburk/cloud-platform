<?php

declare(strict_types=1);

use App\Filament\Pages\ResponseTargetsPage;
use App\Models\Staff;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Modules\Catalog\Domain\Extra;
use Modules\Marketplace\Domain\ServiceSubscription;
use Modules\Support\Application\ResponseTargets;
use Modules\Support\Application\StaffDesk;
use Modules\Support\Domain\Ticket;

/* Response targets (docs/SUPPORT.md §3): by plan and priority, in support hours or around the clock. */

beforeEach(function (): void {
    // Support hours: Monday to Saturday, 09:00–18:00 in Kolkata (as staff would set them in admin).
    DB::table('support_settings')->where('id', 1)->update(['timezone' => 'Asia/Kolkata', 'open_days' => json_encode([1, 2, 3, 4, 5, 6]), 'opens_at' => '09:00', 'closes_at' => '18:00']);
    $this->owner = User::factory()->create()->fresh();
    $this->org = $this->actingAs($this->owner)->postJson('/api/v1/organizations', ['name' => 'Globex'])->json('data.id');
    $this->base = "/api/v1/organizations/{$this->org}/support";
});

it('counts support hours only, across evenings and closed days', function (): void {
    $targets = app(ResponseTargets::class);
    $at = fn (string $local) => CarbonImmutable::parse($local, 'Asia/Kolkata');
    // Thursday 16:00 + 4 business hours: 2 h on Thursday, 2 h from Friday 09:00.
    expect($targets->due($at('2026-12-03 16:00'), 240, false)->setTimezone('Asia/Kolkata')->format('D H:i'))->toBe('Fri 11:00')
        // Saturday 17:30 + 1 hour: 30 min, Sunday is closed, then Monday 09:30.
        ->and($targets->due($at('2026-12-05 17:30'), 60, false)->setTimezone('Asia/Kolkata')->format('D H:i'))->toBe('Mon 09:30')
        // Before opening: the clock starts at 09:00.
        ->and($targets->due($at('2026-12-03 06:00'), 30, false)->setTimezone('Asia/Kolkata')->format('D H:i'))->toBe('Thu 09:30')
        // Around the clock: plain minutes.
        ->and($targets->due($at('2026-12-05 23:00'), 60, true)->setTimezone('Asia/Kolkata')->format('D H:i'))->toBe('Sun 00:00')
        ->and(ResponseTargets::describe(240, false))->toBe('4 business hours')->and(ResponseTargets::describe(60, true))->toBe('1 hour')
        ->and(ResponseTargets::describe(30, false))->toBe('30 minutes');
});

it('takes the plan\'s targets by priority, stops the clock on our answer and starts it on theirs', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-12-03 10:00', 'Asia/Kolkata'));
    $premium = Extra::query()->create(['code' => 'premium_support', 'kind' => 'service', 'name' => 'Premium support', 'quantity_basis' => 'machine', 'service_group' => 'support', 'is_enabled' => false]);
    DB::table('support_targets')->insert(['id' => (string) Str::uuid7(), 'extra_id' => $premium->id, 'normal_minutes' => 120, 'high_minutes' => 60, 'urgent_minutes' => 30, 'around_the_clock' => true]);

    // Without a plan: the standard targets (24 business hours for normal).
    $list = $this->getJson("{$this->base}/tickets")->assertOk()->json('plan');
    expect($list)->toMatchArray(['name' => 'Standard support', 'around_the_clock' => false])->and($list['answers']['normal'])->toBe('24 business hours');

    ServiceSubscription::query()->create(['organization_id' => $this->org, 'extra_id' => $premium->id, 'name' => 'Premium support', 'service_group' => 'support', 'status' => 'active',
        'billing_cycle' => 'monthly', 'price_reference' => ['offering' => 'x', 'charge_type' => 'recurring', 'meter' => null, 'billing_cycle' => 'monthly', 'unit' => 'month']]);
    $ticket = $this->postJson("{$this->base}/tickets", ['subject' => 'Site down', 'category' => 'machines', 'priority' => 'urgent', 'body' => 'Everything returns 502.'])->assertCreated()->json('data');
    expect($ticket['target'])->toMatchArray(['plan' => 'Premium support', 'minutes' => 30, 'text' => '30 minutes'])
        ->and(CarbonImmutable::parse($ticket['respond_by'])->equalTo(now()->addMinutes(30)))->toBeTrue();

    // Staff answer: no clock while it waits on the customer; their reply starts it again.
    $staff = Staff::query()->create(['name' => 'Asha', 'email' => 'asha@jeev.cloud', 'password' => 'a long staff password', 'is_active' => true]);
    $this->travel(12)->minutes();
    app(StaffDesk::class)->reply(Ticket::query()->findOrFail($ticket['id']), $staff, 'Looking now.');
    $answered = Ticket::query()->findOrFail($ticket['id']);
    expect($answered->respond_by)->toBeNull()->and($answered->first_response_at)->not->toBeNull();
    $this->travel(3)->hours();
    $again = $this->postJson("{$this->base}/tickets/{$ticket['id']}/replies", ['body' => 'Still down.'])->assertCreated()->json('data');
    expect(CarbonImmutable::parse($again['respond_by'])->equalTo(now()->addMinutes(30)))->toBeTrue();

    // A lower priority set by staff: the target follows, from the customer's last message.
    app(StaffDesk::class)->update(Ticket::query()->findOrFail($ticket['id']), ['priority' => 'normal']);
    expect(Ticket::query()->findOrFail($ticket['id'])->target_minutes)->toBe(120);
});

it('lets staff set support hours and targets, keeping a standard row', function (): void {
    $staff = Staff::query()->create(['name' => 'Ops', 'email' => 'ops@jeev.cloud', 'password' => 'a long staff password', 'is_active' => true]);
    $this->actingAs($staff, 'staff');
    Livewire::test(ResponseTargetsPage::class)
        ->fillForm(['timezone' => 'Europe/London', 'open_days' => [1, 2, 3, 4, 5], 'opens_at' => '08:00', 'closes_at' => '17:00',
            'targets' => [['plan' => 'standard', 'normal' => 12, 'high' => 4, 'urgent' => 1, 'around_the_clock' => false]]])
        ->call('save')->assertHasNoErrors();
    expect(ResponseTargets::hours())->toBe(['timezone' => 'Europe/London', 'open_days' => [1, 2, 3, 4, 5], 'opens_at' => '08:00', 'closes_at' => '17:00'])
        ->and((int) DB::table('support_targets')->whereNull('extra_id')->value('normal_minutes'))->toBe(720);
});
