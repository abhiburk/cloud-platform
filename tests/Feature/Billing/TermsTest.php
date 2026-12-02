<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Modules\Billing\CloudBill\CloudBillClient;
use Modules\Billing\Domain\BillingProfile;
use Modules\Catalog\Application\CatalogSync;
use Modules\Infrastructure\Simulated\SimulatedCatalog;
use Modules\Notifications\Messages\PortalMessage;
use Modules\Organizations\Domain\Member;

/* Fixed terms (BC2): by resource from CloudBill, and renewal reminders. */

beforeEach(function (): void {
    config(['cloudbill.key' => 'cbk_test_key']);
    app()->forgetInstance(CloudBillClient::class);
    $this->wallet = '5000.00';
    $term = fn (string $item, string $type, string $id, string $name, string $renews, string $next) => ['subscription_item_id' => $item, 'resource' => ['type' => $type, 'external_id' => $id, 'name' => $name],
        'cycle' => ['code' => 'monthly'], 'period' => ['start' => '2026-11-20T00:00:00Z', 'end' => $renews], 'charged' => ['amount' => $next, 'currency' => 'INR'],
        'renews_at' => $renews, 'ends_at' => null, 'next_amount' => ['amount' => $next, 'currency' => 'INR']];
    $this->terms = [
        $term('si_vm', 'compute.instance', 'vm_1', 'web-01', '2026-12-05T00:00:00Z', '679.00'),
        $term('si_ip', 'network.ip_address', 'vm_1', 'web-01 public IPv4', '2026-12-05T00:00:00Z', '300.00'),
        $term('si_vol', 'storage.volume', 'vol_1', 'data (100 GB)', '2027-01-10T00:00:00Z', '800.00'),
    ];
    Http::fake(function (Request $request) {
        $path = (string) parse_url($request->url(), PHP_URL_PATH);

        return match (true) {
            str_ends_with($path, '/billing-accounts/ba_1/unbilled-charges') => Http::response(['data' => ['currency' => 'INR', 'as_of' => '2026-12-02T00:00:00Z',
                'total' => ['amount' => '12.50', 'currency' => 'INR'], 'other' => ['amount' => '0.00', 'currency' => 'INR'], 'resources' => $this->unbilled ?? []]]),
            str_ends_with($path, '/billing-accounts/ba_1/budget') => Http::response(['data' => ['object' => 'budget', 'amount' => $request->method() === 'PUT' && $request['amount'] !== null
                ? ['amount' => $request['amount'], 'currency' => 'INR'] : null, 'thresholds' => $request->method() === 'PUT' ? ($request['thresholds'] ?? []) : [], 'spend' => ['amount' => '120.00', 'currency' => 'INR']]]),
            str_ends_with($path, '/billing-accounts/ba_1/coupons') => $request['code'] === 'LAUNCH20'
                ? Http::response(['data' => ['object' => 'discount_application', 'coupon_code' => 'LAUNCH20', 'status' => 'active', 'periods_remaining' => 3,
                    'discount' => ['name' => 'Launch 20%', 'kind' => 'percentage', 'percent_off' => '0.2', 'duration' => 'repeating', 'duration_periods' => 3]]], 201)
                : Http::response(['code' => 'coupon_expired', 'title' => 'Expired'], 422),
            str_ends_with($path, '/billing-accounts/ba_1/discounts') => Http::response(['data' => [['id' => 'da_1', 'status' => 'ended', 'discount' => ['name' => 'Old']], ['id' => 'da_2', 'status' => 'active', 'discount' => ['name' => 'Launch 20%']]]]),
            str_ends_with($path, '/billing-accounts/ba_1/promotional-credits') => Http::response(['data' => [['id' => 'pc_1', 'amount' => '500.00', 'remaining' => '320.00', 'currency' => 'INR', 'reason' => 'Welcome', 'status' => 'active']]]),
            str_ends_with($path, '/billing-accounts/ba_1/terms') => Http::response(['data' => ['object' => 'list', 'data' => $this->terms]]),
            str_ends_with($path, '/credit') => Http::response(['data' => ['payment_model' => 'prepaid', 'currency' => 'INR', 'wallet' => ['available' => ['amount' => $this->wallet, 'currency' => 'INR']]]]),
            str_ends_with($path, '/wallet') => Http::response(['data' => ['currency' => 'INR', 'low_balance_threshold' => null]]),
            str_ends_with($path, '/settings') => Http::response(['data' => ['settings' => []]]),
            str_ends_with($path, '/billing-setup/options') => Http::response(['data' => ['payment_models' => ['prepaid'], 'countries' => []]]),
            str_ends_with($path, '/pricing/currencies') => Http::response(['data' => [['currency' => 'INR', 'status' => 'active']]]),
            default => Http::response(['code' => 'not_found'], 404),
        };
    });
    $this->owner = User::factory()->create()->fresh();
    $this->org = $this->actingAs($this->owner)->postJson('/api/v1/organizations', ['name' => 'Globex'])->json('data.id');
    BillingProfile::query()->create(['organization_id' => $this->org, 'setup_idempotency_key' => (string) Str::uuid(), 'currency' => 'INR', 'payment_model' => 'prepaid',
        'cloudbill_customer_id' => 'cus_1', 'cloudbill_billing_account_id' => 'ba_1', 'ready_for_service' => true, 'readiness_version' => 1]);
});

it('lists terms by resource, a machine with its IPv4 as one, soonest renewal first', function (): void {
    $terms = $this->getJson("/api/v1/organizations/{$this->org}/billing/terms")->assertOk()->json('data');
    expect(array_map(fn (array $t) => [$t['kind'], $t['name'], $t['next_amount']['amount'], count($t['parts'])], $terms))->toBe([
        ['machine', 'web-01', '979.00', 2], ['volume', 'data (100 GB)', '800.00', 1],
    ])->and(array_column($terms[0]['parts'], 'part'))->toBe(['machine', 'public_ipv4']);

    $member = User::factory()->create();
    Member::query()->create(['organization_id' => $this->org, 'user_id' => $member->id, 'role' => 'member']);
    $this->actingAs($member)->getJson("/api/v1/organizations/{$this->org}/billing/terms")->assertForbidden();
});

it('reminds billing members once, a week before, and warns when the wallet doesn\'t cover it', function (): void {
    Notification::fake();
    $this->travelTo('2026-12-01T04:30:00Z');
    $this->wallet = '500.00';
    $this->artisan('platform:billing:renewal-reminders')->assertSuccessful();
    Notification::assertSentToTimes($this->owner, PortalMessage::class, 1);
    Notification::assertSentTo($this->owner, PortalMessage::class, fn (PortalMessage $n) => $n->title === 'A term renews soon'
        && str_contains($n->body, 'web-01 (5 Dec) renews for INR 979.00') && str_contains($n->body, 'add funds') && $n->level === 'warning');

    $this->artisan('platform:billing:renewal-reminders')->assertSuccessful();   // same terms, same period: not again
    Notification::assertSentToTimes($this->owner, PortalMessage::class, 1);
});

it('lists everything billed now as subscriptions, newest first: hourly ones too, terms joined, ended ones last', function (): void {
    app(SimulatedCatalog::class)->seed();
    app(CatalogSync::class)->sync();
    $project = DB::table('projects')->where('organization_id', $this->org)->value('id');
    $machine = fn (string $name, string $cycle, ?string $ended, int $daysOld = 0) => DB::table('machines')->insertGetId(['id' => $id = (string) Str::uuid7(), 'organization_id' => $this->org, 'project_id' => $project,
        'name' => $name, 'region_id' => DB::table('catalog_regions')->value('id'), 'image_id' => DB::table('catalog_images')->value('id'), 'size_id' => DB::table('catalog_sizes')->value('id'),
        'public_ipv4' => true, 'price_reference' => '{}', 'status' => 'running', 'billing_cycle' => $cycle, 'billed_at' => now(), 'billing_ended_at' => $ended, 'created_at' => now()->subDays($daysOld), 'updated_at' => now()]) ?: $id;
    $web = $machine('web-01', 'monthly', null);
    $machine('batch', 'hourly', null, 3);   // older: after web-01
    $machine('gone', 'hourly', now()->toDateTimeString());
    $this->terms[0]['resource']['external_id'] = $this->terms[1]['resource']['external_id'] = $web;
    $this->unbilled = [['external_resource_type' => 'compute.instance', 'external_resource_id' => $web, 'display_name' => 'web-01', 'amount' => ['amount' => '12.50', 'currency' => 'INR']]];

    $rows = $this->getJson("/api/v1/organizations/{$this->org}/subscriptions")->assertOk()->json('data');
    expect(array_map(fn (array $r) => [$r['kind'], $r['name'], $r['billing'], $r['term']['next_amount']['amount'] ?? null], $rows))->toBe([
        ['machine', 'web-01', 'monthly', '979.00'], ['machine', 'batch', 'hourly', null],
        ['other', 'data (100 GB)', 'monthly', '800.00'],   // billed on a term, not a resource the portal has
        ['machine', 'gone', 'hourly', null],                // ended: last, for the "Ended" filter
    ])->and($rows[3]['ended_at'])->not->toBeNull()->and($rows[0]['ended_at'])->toBeNull()->and($rows[0]['details'])->toContain('Public IPv4')->and($rows[0]['so_far']['amount'])->toBe('12.50')->and($rows[1]['so_far'])->toBeNull()->and($rows[0]['project']['id'])->toBe($project);

    $member = User::factory()->create();
    Member::query()->create(['organization_id' => $this->org, 'user_id' => $member->id, 'role' => 'member']);
    $this->actingAs($member)->getJson("/api/v1/organizations/{$this->org}/subscriptions")->assertForbidden();
});

it('counts a part paid monthly for a year by its instalments, not in what renews', function (): void {
    $this->terms[0]['commitment'] = ['term' => ['start' => '2026-11-20T00:00:00Z', 'end' => '2027-11-20T00:00:00Z'], 'total' => ['amount' => '7990.00', 'currency' => 'INR'],
        'installments' => ['count' => 12, 'invoiced' => 1, 'next' => ['due_at' => '2026-12-20T00:00:00Z', 'amount' => ['amount' => '665.83', 'currency' => 'INR']]],
        'auto_renew' => true, 'downgrade' => 'keep_commitment', 'early_termination' => 'remaining_installments', 'early_termination_fee_now' => ['amount' => '6658.30', 'currency' => 'INR']];
    $this->terms[0]['renews_at'] = '2027-11-20T00:00:00Z';
    $terms = collect($this->getJson("/api/v1/organizations/{$this->org}/billing/terms")->assertOk()->json('data'))->keyBy('kind');

    // The machine: its IPv4 (monthly) renews on 5 Dec for 300; the committed instance is collected by instalments.
    expect($terms['machine']['renews_at'])->toBe('2026-12-05T00:00:00Z')->and($terms['machine']['next_amount']['amount'])->toBe('300.00')
        ->and($terms['machine']['commitment']['installments']['next']['amount']['amount'])->toBe('665.83');

    // Only committed: it renews at the year's end, for another committed year.
    $this->terms[1]['commitment'] = $this->terms[0]['commitment'];
    $this->terms[1]['renews_at'] = '2027-11-20T00:00:00Z';
    $machine = collect($this->getJson("/api/v1/organizations/{$this->org}/billing/terms")->json('data'))->firstWhere('kind', 'machine');
    expect($machine['renews_at'])->toBe('2027-11-20T00:00:00Z')->and($machine['next_amount']['amount'])->toBe('15980.00');
});

it('keeps the monthly budget in CloudBill: billing members see it, billing managers set it', function (): void {
    $this->getJson("/api/v1/organizations/{$this->org}/billing/budget")->assertOk()->assertJsonPath('data.amount', null)->assertJsonPath('data.spend.amount', '120.00');
    $this->putJson("/api/v1/organizations/{$this->org}/billing/budget", ['amount' => '5000', 'thresholds' => [80, 100]])->assertOk()
        ->assertJsonPath('data.amount.amount', '5000')->assertJsonPath('data.thresholds', ['0.8', '1']);
    $this->putJson("/api/v1/organizations/{$this->org}/billing/budget", ['amount' => '-5'])->assertUnprocessable();
    $this->putJson("/api/v1/organizations/{$this->org}/billing/budget", ['amount' => '5000', 'thresholds' => [30]])->assertUnprocessable();

    $member = User::factory()->create();
    Member::query()->create(['organization_id' => $this->org, 'user_id' => $member->id, 'role' => 'billing']);
    $this->actingAs($member)->putJson("/api/v1/organizations/{$this->org}/billing/budget", ['amount' => null])->assertOk();
    $viewer = User::factory()->create();
    Member::query()->create(['organization_id' => $this->org, 'user_id' => $viewer->id, 'role' => 'member']);
    $this->actingAs($viewer)->getJson("/api/v1/organizations/{$this->org}/billing/budget")->assertForbidden();
});

it('redeems coupons and shows the discounts and promotional credits CloudBill keeps', function (): void {
    $this->postJson("/api/v1/organizations/{$this->org}/billing/coupons", ['code' => 'LAUNCH20'])->assertCreated()->assertJsonPath('data.discount.name', 'Launch 20%');
    $this->postJson("/api/v1/organizations/{$this->org}/billing/coupons", ['code' => 'OLD10'])->assertUnprocessable()->assertJsonValidationErrors(['code' => 'That code has expired.']);
    $this->postJson("/api/v1/organizations/{$this->org}/billing/coupons", ['code' => 'bad code!'])->assertUnprocessable();
    Http::assertSent(fn (Request $r): bool => str_ends_with($r->url(), '/coupons') && $r->hasHeader('Idempotency-Key'));

    $this->getJson("/api/v1/organizations/{$this->org}/billing/offers")->assertOk()->assertJsonPath('data.discounts.0.id', 'da_2')   // newest first
        ->assertJsonPath('data.credits.0.remaining', '320.00');

    $viewer = User::factory()->create();
    Member::query()->create(['organization_id' => $this->org, 'user_id' => $viewer->id, 'role' => 'billing']);
    $this->actingAs($viewer)->getJson("/api/v1/organizations/{$this->org}/billing/offers")->assertOk();
    $member = User::factory()->create();
    Member::query()->create(['organization_id' => $this->org, 'user_id' => $member->id, 'role' => 'member']);
    $this->actingAs($member)->postJson("/api/v1/organizations/{$this->org}/billing/coupons", ['code' => 'LAUNCH20'])->assertForbidden();
});
