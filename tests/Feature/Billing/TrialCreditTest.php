<?php

declare(strict_types=1);

use App\Models\Staff;
use App\Models\User;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Modules\Billing\Application\TrialCredits;
use Modules\Billing\Application\Verification;
use Modules\Billing\CloudBill\CloudBillClient;
use Modules\Billing\Domain\BillingProfile;
use Modules\Billing\Domain\KycCheck;

/* The trial credit (CloudBill ADR-0060): asked for once identity is verified, once per person; reminders; balance. */

beforeEach(function (): void {
    config(['cloudbill.key' => 'cbk_test_key', 'cloudbill.webhook_secret' => 'whsec_test']);
    app()->forgetInstance(CloudBillClient::class);
    $this->asked = [];
    $this->trialStatus = 201;
    $this->credits = [];
    $money = fn (string $a) => ['amount' => $a, 'currency' => 'INR'];
    Http::fake(function (Request $request) use ($money) {
        $path = (string) parse_url($request->url(), PHP_URL_PATH);

        return match (true) {
            str_ends_with($path, '/billing-accounts/ba_1/trial-credit') => (function () use ($request) {
                $this->asked[] = $request['identity_key'];

                return $this->trialStatus === 201
                    ? Http::response(['data' => ['id' => 'pc_1', 'kind' => 'trial', 'amount' => '500.00', 'remaining' => '500.00', 'currency' => 'INR', 'status' => 'active',
                        'expires_at' => '2026-12-16T10:00:00.000000+00:00']], 201)
                    : Http::response(['code' => $this->trialStatus === 422 ? 'validation_failed' : 'unavailable', 'title' => 'No'], $this->trialStatus);
            })(),
            str_ends_with($path, '/billing-accounts/ba_1/promotional-credits') => Http::response(['data' => $this->credits]),
            str_ends_with($path, '/billing-accounts/ba_1/credit') => Http::response(['data' => ['payment_model' => 'prepaid', 'currency' => 'INR',
                'wallet' => ['cash' => $money('0.00'), 'reserved' => $money('0.00'), 'available' => $money('0.00')]]]),
            str_ends_with($path, '/billing-accounts/ba_1/wallet') => Http::response(['data' => ['currency' => 'INR', 'low_balance_threshold' => null]]),
            str_ends_with($path, '/billing-accounts/ba_1') => Http::response(['data' => ['id' => 'ba_1', 'timezone' => 'Asia/Kolkata']]),
            str_ends_with($path, '/readiness') => Http::response(['data' => ['billing_account_id' => 'ba_1', 'ready_for_service' => true, 'reason' => null, 'version' => 2]]),
            str_ends_with($path, '/settings') => Http::response(['data' => ['settings' => []]]),
            default => Http::response(['data' => ['id' => 'x']]),
        };
    });
    $this->owner = User::factory()->create()->fresh();
    $this->org = $this->actingAs($this->owner)->postJson('/api/v1/organizations', ['name' => 'Globex'])->json('data.id');
    $this->profile = BillingProfile::query()->create(['organization_id' => $this->org, 'setup_idempotency_key' => (string) Str::uuid(), 'currency' => 'INR', 'payment_model' => 'prepaid',
        'cloudbill_customer_id' => 'cus_1', 'cloudbill_billing_account_id' => 'ba_1', 'ready_for_service' => false, 'readiness_reason' => 'awaiting_verification', 'readiness_version' => 1]);
});

it('asks for the trial once identity is verified, by a keyed hash of who it is, never the number', function (): void {
    app(Verification::class)->verify($this->profile, $this->owner, 'pan', ['pan' => 'AABCG1234M'], 'Globex');

    $key = TrialCredits::identity('pan', 'AABCG1234M');
    expect($this->asked)->toBe([$key])->and($key)->not->toContain('AABCG1234M')
        ->and(KycCheck::query()->sole()->identity_hash)->toBe($key)
        ->and($this->profile->refresh()->trial_credit_status)->toBe('granted')
        ->and($this->profile->trial_credit_expires_at?->toIso8601ZuluString())->toBe('2026-12-16T10:00:00Z');

    app(Verification::class)->verify($this->profile, $this->owner, 'pan', ['pan' => 'AABCG1234M'], 'Globex');   // checked again: not asked again
    expect($this->asked)->toHaveCount(1);
});

it('asks only when a check under review is approved', function (): void {
    $check = app(Verification::class)->verify($this->profile, $this->owner, 'pan', ['pan' => 'AABCG1234P'], 'Globex');   // pending review
    expect($this->asked)->toBe([]);

    $staff = Staff::query()->create(['name' => 'Ops', 'email' => 'ops-trial@jeev.cloud', 'password' => 'a long staff password', 'is_active' => true]);
    Notification::fake();
    app(Verification::class)->review($check, 'verified', null, $staff);
    expect($this->asked)->toBe([TrialCredits::identity('pan', 'AABCG1234P')])->and($this->profile->refresh()->trial_credit_status)->toBe('granted');
});

it('takes a refusal as final and asks again later when CloudBill could not be reached', function (): void {
    $this->trialStatus = 422;    // this person had a trial already
    app(Verification::class)->verify($this->profile, $this->owner, 'pan', ['pan' => 'AABCG1234M'], 'Globex');
    expect($this->profile->refresh()->trial_credit_status)->toBe('refused');
    app(TrialCredits::class)->sweep();
    expect($this->asked)->toHaveCount(1);

    $this->profile->forceFill(['trial_credit_status' => null])->save();
    $this->trialStatus = 503;
    app(TrialCredits::class)->ask($this->profile, KycCheck::query()->sole());
    expect($this->profile->refresh()->trial_credit_status)->toBe('pending');
    $this->trialStatus = 201;
    $this->artisan('platform:billing:trial-credits')->assertSuccessful();
    expect($this->profile->refresh()->trial_credit_status)->toBe('granted');
});

it('reminds three days before a trial with credit left ends, once; and counts the trial in the balance', function (): void {
    $this->profile->forceFill(['trial_credit_status' => 'granted', 'trial_credit_expires_at' => now()->addDays(2)])->save();
    $this->credits = [['kind' => 'trial', 'status' => 'active', 'remaining' => '312.40', 'currency' => 'INR', 'expires_at' => now()->addDays(2)->toIso8601ZuluString()],
        ['kind' => 'given_back', 'status' => 'active', 'remaining' => '10.00', 'currency' => 'INR', 'expires_at' => now()->addDays(2)->toIso8601ZuluString()],
        ['kind' => 'promotional', 'status' => 'active', 'remaining' => '99.00', 'currency' => 'INR', 'expires_at' => null]];

    $balance = $this->getJson("/api/v1/organizations/{$this->org}/billing/balance")->assertOk()->json('data');
    expect($balance['trial']['amount'])->toBe('322.40')->and($balance['level'])->not->toBe('critical');   // the wallet is empty, the trial is not

    $this->artisan('platform:billing:trial-credits')->assertSuccessful();
    $this->artisan('platform:billing:trial-credits')->assertSuccessful();
    $titles = $this->owner->notifications()->get()->pluck('data.title')->all();
    expect($titles)->toBe(['Your trial credit ends soon'])
        ->and($this->owner->notifications()->first()->data['body'])->toStartWith('INR 322.40 of trial credit is left until');
});

/** @param  array<string, mixed>  $object */
function trialEvent(string $id, string $type, array $object): TestResponse
{
    $json = json_encode(['id' => $id, 'type' => $type, 'data' => ['object' => $object]], JSON_THROW_ON_ERROR);
    $at = time();

    return test()->call('POST', '/api/v1/webhooks/cloudbill', [], [], [], ['HTTP_CLOUDBILL_SIGNATURE' => "t={$at},v1=".hash_hmac('sha256', $at.'.'.$json, 'whsec_test'),
        'CONTENT_TYPE' => 'application/json'], $json);
}

it('tells the members when the trial credit is given, used up or ended; credit given back stays quiet', function (): void {
    $credit = fn (string $kind) => ['object' => 'promotional_credit', 'billing_account_id' => 'ba_1', 'kind' => $kind, 'currency' => 'INR', 'amount' => '500.00',
        'remaining' => '0.00', 'expires_at' => '2026-12-16T10:00:00.000000+00:00', 'reason' => 'Trial credit'];
    trialEvent('evt_t1', 'promotional_credit.granted', $credit('trial'))->assertOk();
    trialEvent('evt_t2', 'promotional_credit.granted', $credit('given_back'))->assertOk();
    trialEvent('evt_t3', 'promotional_credit.exhausted', $credit('trial'))->assertOk();
    trialEvent('evt_t4', 'promotional_credit.expired', $credit('trial'))->assertOk();

    expect($this->owner->notifications()->reorder('created_at')->get()->map(fn ($n) => [$n->data['title'], $n->data['link'] ?? $n->data['url'] ?? null])->all())->toBe([
        ['You have INR 500.00 of trial credit', '/'],
        ['Your trial credit is used up', '/billing/add-funds'],
        ['Your trial has ended', '/billing/add-funds'],
    ]);
});
