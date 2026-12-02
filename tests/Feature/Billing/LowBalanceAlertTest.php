<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Modules\Billing\CloudBill\CloudBillClient;
use Modules\Billing\Domain\BillingProfile;
use Modules\Organizations\Domain\Member;

/* The prepaid wallet's low-balance alert, chosen by the customer (CloudBill sends the alert). */

beforeEach(function (): void {
    config(['cloudbill.key' => 'cbk_test_key']);
    app()->forgetInstance(CloudBillClient::class);
    $this->threshold = null;
    $this->patched = [];
    Http::fake(function (Request $request) {
        $path = (string) parse_url($request->url(), PHP_URL_PATH);
        if ($request->method() === 'PATCH' && str_ends_with($path, '/billing-accounts/ba_1/wallet')) {
            $this->patched[] = $request->data();
            $this->threshold = $request['low_balance_threshold'];
        }

        return match (true) {
            str_ends_with($path, '/credit') => Http::response(['data' => ['payment_model' => 'prepaid', 'currency' => 'INR', 'wallet' => ['available' => ['amount' => '1200.00', 'currency' => 'INR']]]]),
            str_ends_with($path, '/wallet') => Http::response(['data' => ['currency' => 'INR', 'low_balance_threshold' => $this->threshold === null ? null : ['amount' => $this->threshold, 'currency' => 'INR']]]),
            str_ends_with($path, '/settings') => Http::response(['data' => ['settings' => ['billing_accounts.ready_minimum_balance' => ['INR' => '500.00']]]]),
            str_ends_with($path, '/billing-setup/options') => Http::response(['data' => ['payment_models' => ['prepaid'], 'default_legal_entity' => true, 'countries' => []]]),
            str_ends_with($path, '/pricing/currencies') => Http::response(['data' => [['currency' => 'INR', 'status' => 'active']]]),
            default => Http::response(['code' => 'not_found'], 404),
        };
    });
    $this->owner = User::factory()->create()->fresh();
    $this->org = $this->actingAs($this->owner)->postJson('/api/v1/organizations', ['name' => 'Globex'])->json('data.id');
    BillingProfile::query()->create(['organization_id' => $this->org, 'setup_idempotency_key' => (string) Str::uuid(), 'currency' => 'INR', 'payment_model' => 'prepaid',
        'cloudbill_customer_id' => 'cus_1', 'cloudbill_billing_account_id' => 'ba_1', 'ready_for_service' => true, 'readiness_version' => 1]);
    $this->url = "/api/v1/organizations/{$this->org}/billing/low-balance-alert";
});

it('uses twice the minimum by default, lets billing people choose another, and goes back to the default', function (): void {
    $this->getJson("/api/v1/organizations/{$this->org}/billing/balance")->assertJsonPath('data.wallet.low_balance_threshold.amount', '1000.00')
        ->assertJsonPath('data.wallet.low_balance_threshold_custom', false)->assertJsonPath('data.level', 'ok');

    $this->putJson($this->url, ['amount' => '1500'])->assertOk()->assertJsonPath('data.wallet.low_balance_threshold.amount', '1500.00')
        ->assertJsonPath('data.wallet.low_balance_threshold_custom', true)->assertJsonPath('data.level', 'low');   // 1,200 left: below the new alert
    $this->putJson($this->url, ['amount' => '400'])->assertUnprocessable()->assertJsonValidationErrors('amount');   // below the minimum
    $this->putJson($this->url, ['amount' => '12.345'])->assertUnprocessable();
    $this->putJson($this->url, ['amount' => null])->assertOk()->assertJsonPath('data.wallet.low_balance_threshold.amount', '1000.00');
    expect($this->patched)->toBe([['low_balance_threshold' => '1500'], ['low_balance_threshold' => null]]);

    $member = User::factory()->create();
    Member::query()->create(['organization_id' => $this->org, 'user_id' => $member->id, 'role' => 'member']);
    $this->actingAs($member)->putJson($this->url, ['amount' => '2000'])->assertForbidden();
});
