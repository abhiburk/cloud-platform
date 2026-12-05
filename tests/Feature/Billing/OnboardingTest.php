<?php

declare(strict_types=1);

use App\Models\Staff;
use App\Models\User;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Modules\Billing\Application\BillingRequirements;
use Modules\Billing\Application\Prices;
use Modules\Billing\Application\Readiness;
use Modules\Billing\Application\Verification;
use Modules\Billing\CloudBill\CloudBillClient;
use Modules\Billing\Domain\BillingProfile;
use Modules\Billing\Domain\KycCheck;
use Modules\Billing\Notifications\BillingStatusChanged;
use Modules\Billing\Notifications\IdentityCheckReviewed;
use Modules\Organizations\Domain\Member;
use Modules\Organizations\Domain\Organization;

/* Billing onboarding with CloudBill (slice 2b), against a fake CloudBill. */

beforeEach(function (): void {
    config(['cloudbill.key' => 'cbk_test_key', 'cloudbill.webhook_secret' => 'whsec_test', 'app.frontend_url' => 'https://cloud-platform.test']);
    app()->forgetInstance(CloudBillClient::class);
    $this->settings = ['customers.verification_required' => 'postpaid', 'billing_accounts.postpaid_requires_approval' => false,
        'billing_accounts.postpaid_requires_payment_method' => true, 'billing_accounts.postpaid_default_credit_limit' => ['INR' => '10000.00'],
        'billing_accounts.ready_minimum_balance' => ['INR' => '500.00'], 'wallet.top_up_minimums' => ['INR' => '100.00']];
    $this->readiness = ['ready_for_service' => false, 'reason' => 'awaiting_top_up', 'version' => 1];
    $this->sent = [];
    $this->legalEntity = true;
    $money = fn (string $a) => ['amount' => $a, 'currency' => 'INR'];
    $this->credit = ['payment_model' => 'prepaid', 'currency' => 'INR', 'credit_limit' => null, 'available_credit' => null, 'over_limit' => false,
        'exposure' => ['total' => $money('0.00')], 'wallet' => ['cash' => $money('2000.00'), 'reserved' => $money('0.00'), 'available' => $money('2000.00')]];
    $this->wallet = ['currency' => 'INR', 'low_balance_threshold' => null];
    // CloudBill's records for billing details (after setup).
    $this->cb = ['customer' => ['id' => 'cus_1', 'type' => 'business', 'legal_name' => 'Globex Technologies Pvt Ltd', 'email' => 'accounts@globex.in', 'country_code' => 'IN'],
        'account' => ['id' => 'ba_1', 'billing_address_id' => 'addr_1', 'tax' => ['tax_id_id' => 'tx_1']],
        'addresses' => [['id' => 'addr_1', 'line1' => '4th floor, Lotus Park', 'line2' => null, 'city' => 'Mumbai', 'region' => null, 'subdivision_code' => 'IN-MH', 'postal_code' => '400069']],
        'tax_ids' => [['id' => 'tx_1', 'type' => 'in_gstin', 'value' => '27AABCG1234M1Z5']]];
    Http::fake(function (Request $request) {
        $this->sent[] = $request;
        $path = (string) parse_url($request->url(), PHP_URL_PATH);
        $method = $request->method();

        return match (true) {
            $method === 'GET' && str_ends_with($path, '/billing-accounts/ba_1/credit') => Http::response(['data' => $this->credit]),
            $method === 'GET' && str_ends_with($path, '/billing-accounts/ba_1/wallet') => Http::response(['data' => $this->wallet]),
            $method === 'GET' && str_ends_with($path, '/customers/cus_1') => Http::response(['data' => $this->cb['customer']]),
            $method === 'PATCH' && str_ends_with($path, '/customers/cus_1') => Http::response(['data' => $this->cb['customer']]),
            $method === 'GET' && str_ends_with($path, '/billing-accounts/ba_1') => Http::response(['data' => $this->cb['account']]),
            $method === 'PATCH' && str_ends_with($path, '/billing-accounts/ba_1') => Http::response(['data' => $this->cb['account']]),
            $method === 'GET' && str_ends_with($path, '/customers/cus_1/addresses') => Http::response(['data' => $this->cb['addresses']]),
            $method === 'PATCH' && str_contains($path, '/customers/cus_1/addresses/') => Http::response(['data' => $this->cb['addresses'][0]]),
            $method === 'GET' && str_ends_with($path, '/customers/cus_1/tax-ids') => Http::response(['data' => $this->cb['tax_ids']]),
            $method === 'POST' && str_ends_with($path, '/customers/cus_1/tax-ids') => str_starts_with((string) $request['value'], '27')
                ? Http::response(['data' => ['id' => 'tx_2', 'type' => $request['type'], 'value' => $request['value']]], 201)
                : Http::response(['code' => 'validation_failed', 'title' => 'Invalid', 'errors' => [['field' => 'value', 'message' => 'The GSTIN state code does not match the address.']]], 422),
            $method === 'DELETE' && str_contains($path, '/customers/cus_1/tax-ids/') => Http::response(['data' => ['id' => 'tx_1', 'status' => 'archived']]),
            str_ends_with($path, '/billing-setup/options') => Http::response(['data' => ['payment_models' => ['prepaid', 'postpaid'], 'default_legal_entity' => $this->legalEntity, 'countries' => [
                ['code' => 'IN', 'name' => 'India', 'subdivisions' => [['code' => 'IN-MH', 'name' => 'Maharashtra']], 'subdivision_required' => true, 'tax_id_required_for_business' => true,
                    'tax_id_types' => [['type' => 'in_gstin', 'label' => 'GSTIN', 'format' => '15 characters', 'example' => '27AAPFU0939F1ZV']]]]]]),
            str_ends_with($path, '/pricing/currencies') => Http::response(['data' => [['currency' => 'INR', 'status' => 'active'], ['currency' => 'EUR', 'status' => 'retired']]]),
            str_ends_with($path, '/settings') => Http::response(['data' => ['settings' => $this->settings + ['api.rate_limit.read_per_minute' => 600]]]),
            str_ends_with($path, '/billing-setups') => Http::response(['data' => ['customer' => ['id' => 'cus_1'], 'billing_account' => ['id' => 'ba_1']]], 201),
            str_ends_with($path, '/readiness') => Http::response(['data' => ['billing_account_id' => 'ba_1', 'changed_at' => '2026-12-01T10:00:00Z', ...$this->readiness]]),
            str_ends_with($path, '/verification') => Http::response(['data' => ['id' => 'cus_1']]),
            str_ends_with($path, '/top-up-links') => Http::response(['data' => ['url' => 'https://cloud-bill.test/pay/tl_1', 'amount' => ['amount' => '2000.00', 'currency' => 'INR'],
                'tax' => ['amount' => '360.00', 'currency' => 'INR'], 'total' => ['amount' => '2360.00', 'currency' => 'INR'], 'expires_at' => '2026-12-02T10:00:00Z']], 201),
            str_ends_with($path, '/setup-links') => Http::response(['data' => ['url' => 'https://cloud-bill.test/setup/sl_1', 'expires_at' => '2026-12-02T10:00:00Z']], 201),
            default => Http::response(['code' => 'not_found', 'title' => 'Not found'], 404),
        };
    });

    $this->owner = User::factory()->create()->fresh();
    $this->org = $this->actingAs($this->owner)->postJson('/api/v1/organizations', ['name' => 'Globex Technologies'])->json('data.id');
    $this->base = "/api/v1/organizations/{$this->org}/billing";
});

function details(array $overrides = []): array
{
    return array_replace_recursive([
        'customer' => ['type' => 'business', 'legal_name' => 'Globex Technologies Pvt Ltd', 'email' => 'Accounts@Globex.in', 'country_code' => 'in'],
        'address' => ['line1' => '4th floor, Lotus Park', 'city' => 'Mumbai', 'subdivision_code' => 'IN-MH', 'postal_code' => '400069'],
        'tax_id' => ['type' => 'in_gstin', 'value' => '27AABCG1234M1Z5'],
        'billing_account' => ['currency' => 'INR', 'payment_model' => 'prepaid'],
    ], $overrides);
}

function signed(string $body, string $secret = 'whsec_test', ?int $at = null): array
{
    $at ??= time();

    return ['CloudBill-Signature' => "t={$at},v1=".hash_hmac('sha256', $at.'.'.$body, $secret), 'Content-Type' => 'application/json'];
}

it('asks what CloudBill requires: countries, models, active currencies and the relevant settings only', function (): void {
    $data = $this->getJson("{$this->base}/requirements")->assertOk()->json('data');

    expect($data['countries'][0]['tax_id_types'][0]['label'])->toBe('GSTIN')
        ->and($data['payment_models'])->toBe(['prepaid', 'postpaid'])
        ->and($data['currencies'])->toBe(['INR'])
        ->and($data['settings'])->toHaveKey('customers.verification_required')->not->toHaveKey('api.rate_limit.read_per_minute');
    $this->getJson("{$this->base}/onboarding")->assertOk()->assertJsonPath('data.next', 'billing_details')->assertJsonPath('data.set_up', false);
});

it('sets billing up in one idempotent call keyed to the organization', function (): void {
    $state = $this->postJson("{$this->base}/setup", details())->assertCreated()->json('data');
    expect($state)->toMatchArray(['set_up' => true, 'next' => 'add_funds', 'payment_model' => 'prepaid', 'currency' => 'INR', 'minimum_top_up' => '500.00']);

    $setup = collect($this->sent)->first(fn (Request $r) => str_ends_with($r->url(), '/billing-setups'));
    $profile = BillingProfile::query()->sole();
    expect($setup->header('Idempotency-Key')[0])->toStartWith('setup-')
        ->and($setup['customer']['external_id'])->toBe($this->org)
        ->and($setup['customer']['email'])->toBe('accounts@globex.in')
        ->and($setup['address']['country_code'])->toBe('IN')
        ->and($setup['billing_account']['name'])->toBe('Globex Technologies')
        ->and($profile->only(['cloudbill_customer_id', 'cloudbill_billing_account_id']))->toBe(['cloudbill_customer_id' => 'cus_1', 'cloudbill_billing_account_id' => 'ba_1']);

    $this->postJson("{$this->base}/setup", details())->assertStatus(409);
});

it('reuses the idempotency key for an identical retry and uses a new one for corrected details', function (): void {
    Http::swap(new Factory);
    $keys = [];
    Http::fake(function (Request $request) use (&$keys) {
        $path = (string) parse_url($request->url(), PHP_URL_PATH);
        if (str_ends_with($path, '/billing-setups')) {
            $keys[] = $request->header('Idempotency-Key')[0];

            return count($keys) < 3
                ? Http::response(['code' => 'validation_failed', 'title' => 'Invalid', 'errors' => [['field' => 'address.subdivision_code', 'code' => 'required', 'message' => 'Choose the state or province.']]], 422)
                : Http::response(['data' => ['customer' => ['id' => 'cus_1'], 'billing_account' => ['id' => 'ba_1']]], 201);
        }

        return match (true) {
            str_ends_with($path, '/billing-setup/options') => Http::response(['data' => ['payment_models' => ['prepaid'], 'default_legal_entity' => true, 'countries' => []]]),
            str_ends_with($path, '/pricing/currencies') => Http::response(['data' => [['currency' => 'INR', 'status' => 'active']]]),
            str_ends_with($path, '/settings') => Http::response(['data' => ['settings' => []]]),
            default => Http::response(['data' => ['billing_account_id' => 'ba_1', 'ready_for_service' => false, 'reason' => 'awaiting_top_up', 'version' => 1]]),
        };
    });
    app()->forgetInstance(CloudBillClient::class);

    $missingState = details(['address' => ['subdivision_code' => null]]);
    $this->postJson("{$this->base}/setup", $missingState)->assertUnprocessable();
    $this->postJson("{$this->base}/setup", $missingState)->assertUnprocessable();
    $this->postJson("{$this->base}/setup", details())->assertCreated();

    expect($keys[0])->toBe($keys[1])->and($keys[2])->not->toBe($keys[0]);
});

it('puts CloudBill\'s field errors on the same fields', function (): void {
    Http::swap(new Factory);
    Http::fake([
        '*/billing-setup/options' => Http::response(['data' => ['payment_models' => ['prepaid', 'postpaid'], 'default_legal_entity' => true, 'countries' => []]]),
        '*/pricing/currencies' => Http::response(['data' => [['currency' => 'INR', 'status' => 'active']]]),
        '*/settings' => Http::response(['data' => ['settings' => []]]),
        '*/billing-setups' => Http::response(['code' => 'validation_failed', 'title' => 'Invalid', 'errors' => [
            ['field' => 'tax_id.value', 'code' => 'mismatch', 'message' => 'The GSTIN is registered in Karnataka (29), not in the address state.']]], 422),
    ]);
    app()->forgetInstance(CloudBillClient::class);

    $this->postJson("{$this->base}/setup", details())->assertUnprocessable()
        ->assertJsonPath('errors', ['tax_id.value' => ['The GSTIN is registered in Karnataka (29), not in the address state.']]);
    expect(BillingProfile::query()->sole()->isSetUp())->toBeFalse();

    // Our own rule: India needs a PIN code.
    $this->postJson("{$this->base}/setup", details(['address' => ['postal_code' => null]]))->assertUnprocessable()->assertJsonValidationErrors('address.postal_code');
});

it('lets owner and billing set billing details, admin pay in, members only look', function (): void {
    $roles = [];
    foreach (['admin', 'billing', 'member'] as $role) {
        $roles[$role] = User::factory()->create()->fresh();
        Member::query()->create(['organization_id' => $this->org, 'user_id' => $roles[$role]->id, 'role' => $role]);
    }

    $this->actingAs($roles['member'])->getJson("{$this->base}/onboarding")->assertOk();
    $this->actingAs($roles['member'])->postJson("{$this->base}/setup", details())->assertForbidden();
    $this->actingAs($roles['admin'])->postJson("{$this->base}/setup", details())->assertForbidden();
    $this->actingAs($roles['billing'])->postJson("{$this->base}/setup", details())->assertCreated();

    $this->actingAs($roles['member'])->postJson("{$this->base}/top-up-link", ['amount' => '2000'])->assertForbidden();
    $this->actingAs($roles['admin'])->postJson("{$this->base}/top-up-link", ['amount' => '2000'])->assertCreated();

    $this->actingAs(User::factory()->create()->fresh())->getJson("{$this->base}/onboarding")->assertNotFound();
});

it('follows CloudBill\'s readiness reason for the next step', function (): void {
    $this->postJson("{$this->base}/setup", details(['billing_account' => ['payment_model' => 'postpaid']]))->assertCreated();

    foreach (['awaiting_verification' => 'verification', 'verification_rejected' => 'verification', 'awaiting_payment_method' => 'payment_method',
        'awaiting_postpaid_approval' => 'approval', 'postpaid_rejected' => 'postpaid_rejected', 'account_suspended' => 'blocked'] as $reason => $next) {
        $this->readiness = ['ready_for_service' => false, 'reason' => $reason, 'version' => $this->readiness['version'] + 1];
        $this->getJson("{$this->base}/onboarding")->assertJsonPath('data.next', $next)->assertJsonPath('data.readiness_reason', $reason);
    }
    $this->readiness = ['ready_for_service' => true, 'reason' => null, 'version' => 99];
    $this->getJson("{$this->base}/onboarding")->assertJsonPath('data.next', 'ready')->assertJsonPath('data.starting_credit_limit', '10000.00')
        ->assertJsonPath('data.verification_applies', true);
});

it('sends CloudBill the identity check result, never the PAN', function (): void {
    $this->postJson("{$this->base}/setup", details(['billing_account' => ['payment_model' => 'postpaid']]))->assertCreated();
    $this->readiness = ['ready_for_service' => false, 'reason' => 'awaiting_verification', 'version' => 2];

    $this->postJson("{$this->base}/verification", ['method' => 'pan', 'pan' => 'aabcg 1234p'])->assertOk()->assertJsonPath('data.verification.status', 'pending');
    $this->readiness['version'] = 3;
    $this->getJson("{$this->base}/onboarding")->assertJsonPath('data.next', 'verification_pending');

    $this->postJson("{$this->base}/verification", ['method' => 'pan', 'pan' => 'AABCG1234X'])->assertOk()->assertJsonPath('data.verification.status', 'rejected');
    $this->postJson("{$this->base}/verification", ['method' => 'pan', 'pan' => '1234'])->assertUnprocessable()->assertJsonValidationErrors('pan');

    $calls = collect($this->sent)->filter(fn (Request $r) => str_ends_with($r->url(), '/customers/cus_1/verification'))->values();
    expect($calls)->toHaveCount(2)
        ->and($calls[0]->data())->toMatchArray(['status' => 'pending', 'method' => 'pan'])
        ->and($calls[1]->data()['note'])->toContain('does not match');
    foreach ($calls as $call) {
        expect($call->body())->not->toContain('AABCG1234');
    }
    expect(KycCheck::query()->pluck('status')->sort()->values()->all())->toBe(['pending', 'rejected'])
        ->and(json_encode(KycCheck::query()->get()->toArray()))->not->toContain('AABCG1234');
});

it('enforces the smallest first top-up and returns CloudBill\'s amount, tax and total', function (): void {
    $this->postJson("{$this->base}/top-up-link", ['amount' => '2000'])->assertStatus(409);   // billing not set up yet
    $this->postJson("{$this->base}/setup", details())->assertCreated();

    $this->postJson("{$this->base}/top-up-link", ['amount' => '499.99'])->assertUnprocessable()->assertJsonPath('errors.amount.0', 'The smallest first top-up is INR 500.00.');
    $link = $this->postJson("{$this->base}/top-up-link", ['amount' => '2000'])->assertCreated()->json('data');
    expect($link['url'])->toBe('https://cloud-bill.test/pay/tl_1')->and($link['total']['amount'])->toBe('2360.00');

    $sent = collect($this->sent)->first(fn (Request $r) => str_ends_with($r->url(), '/top-up-links'));
    expect($sent['return_url'])->toBe('https://cloud-platform.test/onboarding?returned=top-up');

    $this->postJson("{$this->base}/payment-method-link", ['type' => 'card'])->assertCreated()->assertJsonPath('data.url', 'https://cloud-bill.test/setup/sl_1');
});

it('accepts only signed, fresh webhooks and applies each readiness change once, in version order', function (): void {
    $this->postJson("{$this->base}/setup", details())->assertCreated();   // readiness version 1: awaiting_top_up
    $event = fn (string $id, int $version, bool $ready) => json_encode(['id' => $id, 'type' => 'billing_account.readiness_changed', 'aggregate' => ['type' => 'billing_account', 'id' => 'ba_1', 'version' => $version],
        'data' => ['object' => ['object' => 'billing_account_readiness', 'billing_account_id' => 'ba_1', 'ready_for_service' => $ready, 'reason' => $ready ? null : 'awaiting_top_up', 'changed_at' => '2026-12-01T10:05:00Z', 'version' => $version]]]);
    $post = fn (string $body, array $headers) => $this->call('POST', '/api/v1/webhooks/cloudbill', [], [], [], collect($headers)->mapWithKeys(fn ($v, $k) => ['HTTP_'.strtoupper(str_replace('-', '_', $k)) => $v])->all(), $body);

    $ready = $event('evt_2', 2, true);
    $post($ready, signed($ready, 'wrong-secret'))->assertUnauthorized();
    $post($ready, signed($ready, at: time() - 600))->assertUnauthorized();
    $post($ready, [])->assertUnauthorized();

    $post($ready, signed($ready))->assertOk()->assertJsonPath('received', true);
    expect(BillingProfile::query()->sole()->only(['ready_for_service', 'readiness_version']))->toBe(['ready_for_service' => true, 'readiness_version' => 2]);

    $post($ready, signed($ready))->assertOk()->assertJsonPath('duplicate', true);
    $stale = $event('evt_1', 1, false);
    $post($stale, signed($stale))->assertOk();
    expect(BillingProfile::query()->sole()->ready_for_service)->toBeTrue();   // the older version did not win
});

it('offers the payment simulation only in local development', function (): void {
    $this->postJson("{$this->base}/setup", details())->assertCreated();

    $this->postJson("{$this->base}/simulate-payment")->assertNotFound();
    $this->getJson("{$this->base}/onboarding")->assertJsonPath('data.simulation_available', false);
});

it('lets resources be created only while CloudBill says the account is ready', function (): void {
    // Stands in for slice 3's create endpoints, which carry the same middleware.
    Route::middleware(['api', 'auth:sanctum', 'billing.ready'])
        ->post('/api/v1/organizations/{organization}/gate-probe', fn () => response()->json(['created' => true], 201));
    $probe = "/api/v1/organizations/{$this->org}/gate-probe";

    $this->postJson($probe)->assertStatus(409)->assertJsonPath('code', 'billing_not_ready')->assertJsonPath('message', 'Set up billing before creating resources.');

    $this->postJson("{$this->base}/setup", details())->assertSuccessful();
    $this->postJson($probe)->assertStatus(409)->assertJsonPath('reason', 'awaiting_top_up');

    // Ready in CloudBill before the webhook arrived: the gate asks CloudBill and lets the request through.
    $this->readiness = ['ready_for_service' => true, 'reason' => null, 'version' => 2];
    $this->postJson($probe)->assertCreated();
    expect(BillingProfile::query()->sole()->ready_for_service)->toBeTrue();

    // Suspended later (webhook): refused again.
    $this->readiness = ['ready_for_service' => false, 'reason' => 'suspended', 'version' => 3];
    app(Readiness::class)->apply(['billing_account_id' => 'ba_1', 'changed_at' => '2026-12-01T11:00:00Z', ...$this->readiness]);
    $this->postJson($probe)->assertStatus(409)->assertJsonPath('reason', 'suspended');

    // Someone outside the organization learns nothing.
    $this->actingAs(User::factory()->create()->fresh())->postJson($probe)->assertNotFound();
});

it('names an automatically created organization after the legal name, and keeps one the customer named', function (): void {
    $priya = User::factory()->create(['name' => 'Priya Shah'])->fresh();
    $personal = $this->actingAs($priya)->postJson('/api/v1/organizations', ['name' => 'Priya Shah'])->json('data.id');
    $this->postJson("/api/v1/organizations/{$personal}/billing/setup", details())->assertCreated();
    expect(Organization::query()->find($personal)->name)->toBe('Globex Technologies Pvt Ltd');
    $setup = collect($this->sent)->last(fn (Request $r) => str_ends_with($r->url(), '/billing-setups'));
    expect($setup['billing_account']['name'])->toBe('Globex Technologies Pvt Ltd');

    BillingProfile::query()->where('organization_id', $personal)->delete();   // the fake CloudBill hands out the same ids
    $this->actingAs($this->owner)->postJson("{$this->base}/setup", details())->assertCreated();
    expect(Organization::query()->find($this->org)->name)->toBe('Globex Technologies');
});

it('tells the customer sign-ups are paused when CloudBill has no seller, and alerts staff once', function (): void {
    $this->legalEntity = false;
    Log::spy();
    $this->getJson("{$this->base}/onboarding")->assertJsonPath('data.next', 'paused');
    $this->getJson("{$this->base}/onboarding")->assertJsonPath('data.next', 'paused');
    Log::shouldHaveReceived('critical')->once();
});

it('emails members with billing access when the account becomes ready or pay later is refused, once per change', function (): void {
    Notification::fake();
    $this->postJson("{$this->base}/setup", details())->assertCreated();
    $member = User::factory()->create()->fresh();
    Member::query()->create(['organization_id' => $this->org, 'user_id' => $member->id, 'role' => 'member']);
    $readiness = app(Readiness::class);

    $readiness->apply(['billing_account_id' => 'ba_1', 'ready_for_service' => true, 'reason' => null, 'version' => 5, 'changed_at' => '2026-12-01T10:00:00Z']);
    $readiness->apply(['billing_account_id' => 'ba_1', 'ready_for_service' => true, 'reason' => null, 'version' => 5, 'changed_at' => '2026-12-01T10:00:00Z']);
    Notification::assertSentToTimes($this->owner, BillingStatusChanged::class, 1);
    Notification::assertNotSentTo($member, BillingStatusChanged::class);   // no billing access, no billing email

    $readiness->apply(['billing_account_id' => 'ba_1', 'ready_for_service' => false, 'reason' => 'postpaid_rejected', 'version' => 6, 'changed_at' => '2026-12-01T11:00:00Z']);
    Notification::assertSentToTimes($this->owner, BillingStatusChanged::class, 2);
});

it('lets staff decide an identity check under review, tells CloudBill and emails the customer', function (): void {
    Notification::fake();
    $this->settings['customers.verification_required'] = 'all';
    app(BillingRequirements::class)->forget();
    $this->postJson("{$this->base}/setup", details())->assertCreated();
    $this->readiness = ['ready_for_service' => false, 'reason' => 'awaiting_verification', 'version' => 2];
    $this->postJson("{$this->base}/verification", ['method' => 'pan', 'pan' => 'AABCG1234P'])->assertOk()->assertJsonPath('data.next', 'verification_pending');

    $check = KycCheck::query()->sole();
    $staff = Staff::query()->create(['name' => 'Ops', 'email' => 'ops@jeev.cloud', 'password' => 'a long staff password', 'is_active' => true]);
    $this->readiness = ['ready_for_service' => false, 'reason' => 'awaiting_top_up', 'version' => 3];
    app(Verification::class)->review($check, 'verified', null, $staff);

    expect($check->refresh()->status)->toBe('verified')->and($check->reviewed_by)->toBe($staff->id);
    $sent = collect($this->sent)->last(fn (Request $r) => str_ends_with($r->url(), '/customers/cus_1/verification'));
    expect($sent['status'])->toBe('verified')->and($sent['method'])->toBe('pan')->and($sent->body())->not->toContain('AABCG1234P');
    Notification::assertSentTo($this->owner, IdentityCheckReviewed::class);
    $this->getJson("{$this->base}/onboarding")->assertJsonPath('data.next', 'add_funds');

    expect(fn () => app(Verification::class)->review($check, 'rejected', 'x', $staff))->toThrow(DomainException::class);
});

it('reads and corrects billing details in CloudBill after setup', function (): void {
    $this->getJson("{$this->base}/details")->assertStatus(409);
    $this->postJson("{$this->base}/setup", details())->assertCreated();

    $this->getJson("{$this->base}/details")->assertOk()
        ->assertJsonPath('data.customer.legal_name', 'Globex Technologies Pvt Ltd')->assertJsonPath('data.address.city', 'Mumbai')
        ->assertJsonPath('data.tax_id.value', '27AABCG1234M1Z5')->assertJsonPath('data.country_code', 'IN')->assertJsonPath('data.payment_model', 'prepaid');

    $body = ['customer' => ['legal_name' => 'Globex Technologies Pvt Ltd', 'email' => 'billing@globex.in'],
        'address' => ['line1' => '4th floor, Lotus Park', 'city' => 'Mumbai', 'subdivision_code' => 'IN-MH', 'postal_code' => '400070'],
        'tax_id' => ['type' => 'in_gstin', 'value' => '27 aabcg1234m1z6']];
    $this->sent = [];
    $this->patchJson("{$this->base}/details", $body)->assertOk();
    $calls = collect($this->sent)->filter(fn (Request $r) => $r->method() !== 'GET')->map(fn (Request $r) => $r->method().' '.parse_url($r->url(), PHP_URL_PATH))->values()->all();
    expect($calls)->toBe([
        'PATCH /api/v1/customers/cus_1', 'PATCH /api/v1/customers/cus_1/addresses/addr_1',
        'POST /api/v1/customers/cus_1/tax-ids', 'PATCH /api/v1/billing-accounts/ba_1', 'DELETE /api/v1/customers/cus_1/tax-ids/tx_1',
    ]);
    $customerPatch = collect($this->sent)->first(fn (Request $r) => $r->method() === 'PATCH' && str_ends_with($r->url(), '/customers/cus_1'));
    expect($customerPatch->data())->toBe(['email' => 'billing@globex.in']);
    $taxPost = collect($this->sent)->first(fn (Request $r) => $r->method() === 'POST');
    expect($taxPost['value'])->toBe('27AABCG1234M1Z6')->and($taxPost->hasHeader('Idempotency-Key'))->toBeTrue();

    // CloudBill's refusal lands on the form's own field; a business in India can't drop its GSTIN.
    $this->patchJson("{$this->base}/details", [...$body, 'tax_id' => ['type' => 'in_gstin', 'value' => '29AABCG1234M1Z6']])
        ->assertUnprocessable()->assertJsonValidationErrors(['tax_id.value' => 'state code']);
    $this->patchJson("{$this->base}/details", [...$body, 'tax_id' => null])->assertUnprocessable()->assertJsonValidationErrors('tax_id.value');

    // Only owner and billing roles change details.
    $member = User::factory()->create()->fresh();
    Member::query()->create(['organization_id' => $this->org, 'user_id' => $member->id, 'role' => 'member']);
    $this->actingAs($member)->patchJson("{$this->base}/details", $body)->assertForbidden();
});

it('shows the prepaid balance from CloudBill with a level against CloudBill\'s own thresholds', function (): void {
    $this->getJson("{$this->base}/balance")->assertStatus(409);
    $this->postJson("{$this->base}/setup", details())->assertCreated();
    $money = fn (string $a) => ['amount' => $a, 'currency' => 'INR'];

    // ready_minimum_balance is 500: twice that is the low mark when the wallet has no threshold of its own.
    $this->getJson("{$this->base}/balance")->assertOk()->assertJsonPath('data.level', 'ok')
        ->assertJsonPath('data.wallet.available.amount', '2000.00')->assertJsonPath('data.wallet.low_balance_threshold.amount', '1000.00')
        ->assertJsonPath('data.wallet.minimum_top_up.amount', '500.00');   // first top-up: enough to be ready
    $this->credit['wallet']['available'] = $money('999.99');
    $this->getJson("{$this->base}/balance")->assertJsonPath('data.level', 'low');
    $this->credit['wallet']['available'] = $money('500.00');
    $this->getJson("{$this->base}/balance")->assertJsonPath('data.level', 'critical');
    $this->wallet['low_balance_threshold'] = $money('3000.00');
    $this->credit['wallet']['available'] = $money('2500.00');
    $this->getJson("{$this->base}/balance")->assertJsonPath('data.level', 'low')->assertJsonPath('data.wallet.low_balance_threshold.amount', '3000.00');

    // A plain member (no billing access) sees nothing.
    $member = User::factory()->create()->fresh();
    Member::query()->create(['organization_id' => $this->org, 'user_id' => $member->id, 'role' => 'member']);
    $this->actingAs($member)->getJson("{$this->base}/balance")->assertForbidden();
});

it('shows credit used and left for pay later', function (): void {
    $this->postJson("{$this->base}/setup", details(['billing_account' => ['payment_model' => 'postpaid']]))->assertCreated();
    $money = fn (string $a) => ['amount' => $a, 'currency' => 'INR'];
    $this->credit = [...$this->credit, 'payment_model' => 'postpaid', 'credit_limit' => $money('10000.00'), 'exposure' => ['total' => $money('2340.00')], 'available_credit' => $money('7660.00')];

    $this->getJson("{$this->base}/balance")->assertOk()->assertJsonPath('data.payment_model', 'postpaid')->assertJsonPath('data.level', 'ok')
        ->assertJsonPath('data.credit.used.amount', '2340.00')->assertJsonPath('data.credit.available.amount', '7660.00')->assertJsonPath('data.wallet', null);
    $this->credit['available_credit'] = $money('1999.00');
    $this->getJson("{$this->base}/balance")->assertJsonPath('data.level', 'low');
    $this->credit = [...$this->credit, 'available_credit' => $money('0.00'), 'over_limit' => true];
    $this->getJson("{$this->base}/balance")->assertJsonPath('data.level', 'critical')->assertJsonPath('data.credit.over_limit', true);
});

it('lets a ready account top up from the minimum top-up and come back to Billing, not onboarding', function (): void {
    $this->postJson("{$this->base}/setup", details())->assertCreated();
    $this->readiness = ['ready_for_service' => true, 'reason' => null, 'version' => 2];
    $this->getJson("{$this->base}/onboarding")->assertJsonPath('data.next', 'ready');

    $this->postJson("{$this->base}/top-up-link", ['amount' => '99.00'])->assertUnprocessable()->assertJsonValidationErrors(['amount' => 'smallest top-up is INR 100.00']);
    $this->postJson("{$this->base}/top-up-link", ['amount' => '100.00'])->assertCreated();
    $link = collect($this->sent)->last(fn (Request $r) => str_ends_with($r->url(), '/top-up-links'));
    expect($link['return_url'])->toBe('https://cloud-platform.test/billing/add-funds?returned=top-up');
    $this->getJson("{$this->base}/balance")->assertJsonPath('data.wallet.minimum_top_up.amount', '100.00');
});

it('keeps setup finished once the account was ready: an empty wallet later asks for funds, not setup again', function (): void {
    Notification::fake();
    $this->postJson("{$this->base}/setup", details())->assertCreated();
    $this->getJson("{$this->base}/onboarding")->assertJsonPath('data.onboarded', false)->assertJsonPath('data.next', 'add_funds');
    $apply = fn (bool $ready, int $version) => app(Readiness::class)->apply(['billing_account_id' => 'ba_1', 'ready_for_service' => $ready,
        'reason' => $ready ? null : 'awaiting_top_up', 'changed_at' => '2026-12-01T10:05:00Z', 'version' => $version]);

    $apply(true, 2);
    $apply(false, 3);   // the wallet ran out
    $this->readiness = ['ready_for_service' => false, 'reason' => 'awaiting_top_up', 'version' => 3];

    $this->getJson("{$this->base}/onboarding")->assertJsonPath('data.onboarded', true)->assertJsonPath('data.ready_for_service', false);
    Route::middleware(['api', 'auth:sanctum', 'billing.ready'])->post('/api/v1/organizations/{organization}/gate-probe', fn () => response()->json([], 201));
    $this->postJson("/api/v1/organizations/{$this->org}/gate-probe")->assertStatus(409)
        ->assertJsonPath('message', 'Your wallet is below the minimum balance. Add funds (Billing → Add funds) to create resources.');
    // A later top-up is an ordinary one (back to Billing), and being ready again sends no second "you're ready" email.
    $this->postJson("{$this->base}/top-up-link", ['amount' => '100.00'])->assertCreated();
    expect(collect($this->sent)->last(fn (Request $r) => str_ends_with($r->url(), '/top-up-links'))['return_url'])
        ->toBe('https://cloud-platform.test/billing/add-funds?returned=top-up');
    $apply(true, 4);
    Notification::assertSentTimes(BillingStatusChanged::class, 1);
});

it('drops cached prices when CloudBill announces a price or book change', function (): void {
    Cache::put('prices.priced-offerings', ['x' => true], 60);
    Cache::put('prices.book.cus_1', ['code' => 'list'], 60);
    $generation = Cache::get('prices.generation', 0);
    $body = json_encode(['id' => (string) Str::uuid(), 'type' => 'price_book.assignment_changed',
        'data' => ['object' => ['object' => 'price_book_assignment', 'customer_id' => 'cus_1', 'billing_account_id' => null, 'price_book' => 'wholesale']]], JSON_THROW_ON_ERROR);
    $this->call('POST', '/api/v1/webhooks/cloudbill', [], [], [], collect(signed($body))->mapWithKeys(fn ($v, $k) => ['HTTP_'.strtoupper(str_replace('-', '_', $k)) => $v])->all(), $body)
        ->assertOk();
    expect(Cache::get('prices.priced-offerings'))->toBeNull()
        ->and(Cache::get('prices.book.cus_1'))->toBeNull()
        ->and(Cache::get('prices.generation'))->toBe($generation + 1)
        ->and(Prices::EVENTS)->toContain('price.activated');   // the endpoint subscribes to it
});
