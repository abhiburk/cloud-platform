<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Modules\Billing\CloudBill\CloudBillClient;
use Modules\Billing\Domain\BillingProfile;
use Modules\Organizations\Domain\Member;
use Modules\Organizations\Domain\Organization;

/* Saved payment methods (B3), against a fake CloudBill. */

const PM_CARD = '00000000-0000-7000-8000-0000000000c1';
const PM_UPI = '00000000-0000-7000-8000-0000000000c2';
const PM_OTHER = '00000000-0000-7000-8000-0000000000c9';

beforeEach(function (): void {
    config(['cloudbill.key' => 'cbk_test_key', 'app.frontend_url' => 'https://cloud-platform.test']);
    app()->forgetInstance(CloudBillClient::class);
    $this->sent = [];
    $method = fn (string $id, string $account, string $type, bool $default) => ['id' => $id, 'billing_account_id' => $account, 'type' => $type, 'display_brand' => $type === 'card' ? 'Visa' : null,
        'display_last4' => $type === 'card' ? '4242' : null, 'expiry_month' => 8, 'expiry_year' => 2028, 'mandate' => null, 'is_default' => $default, 'status' => 'active',
        'provider_method_ref' => 'token_secret', 'created_at' => '2026-11-30T10:00:00Z'];
    $this->methods = [PM_UPI => $method(PM_UPI, 'ba_1', 'upi_autopay', false), PM_CARD => $method(PM_CARD, 'ba_1', 'card', true), PM_OTHER => $method(PM_OTHER, 'ba_other', 'card', true)];
    Http::fake(function (Request $request) {
        $this->sent[] = $request;
        $path = (string) parse_url($request->url(), PHP_URL_PATH);

        return match (true) {
            str_ends_with($path, '/billing-accounts/ba_1/payment-methods') => Http::response(['data' => array_values($this->methods)]),
            str_ends_with($path, '/payment-methods/setup-links') => Http::response(['data' => ['url' => 'https://cloud-bill.test/setup/sl_1', 'expires_at' => '2026-12-02T10:00:00Z']], 201),
            preg_match('#/payment-methods/([0-9a-f-]{36})/revoke$#', $path, $m) === 1 => Http::response(['data' => [...$this->methods[$m[1]], 'status' => 'revoked']]),
            preg_match('#/payment-methods/([0-9a-f-]{36})$#', $path, $m) === 1 => isset($this->methods[$m[1]])
                ? Http::response(['data' => $request->method() === 'PATCH' ? [...$this->methods[$m[1]], 'is_default' => true] : $this->methods[$m[1]]])
                : Http::response(['code' => 'not_found'], 404),
            default => Http::response(['code' => 'not_found'], 404),
        };
    });
    $this->owner = User::factory()->create()->fresh();
    $this->org = $this->actingAs($this->owner)->postJson('/api/v1/organizations', ['name' => 'Globex Technologies'])->json('data.id');
    BillingProfile::for(Organization::query()->findOrFail($this->org))->forceFill(['cloudbill_customer_id' => 'cus_1', 'cloudbill_billing_account_id' => 'ba_1',
        'currency' => 'INR', 'payment_model' => 'prepaid'])->save();
    $this->base = "/api/v1/organizations/{$this->org}/payment-methods";
});

it('lists the account\'s saved methods, default first, without gateway tokens or another account\'s', function (): void {
    $list = $this->getJson($this->base)->assertOk()->json('data');
    expect(array_column($list, 'id'))->toBe([PM_CARD, PM_UPI])
        ->and($list[0])->toMatchArray(['type' => 'card', 'brand' => 'Visa', 'last4' => '4242', 'is_default' => true])
        ->and(json_encode($list))->not->toContain('token_secret');
});

it('adds one through CloudBill\'s hosted page that returns to the payment methods page', function (): void {
    $this->postJson($this->base, ['type' => 'card'])->assertCreated()->assertJsonPath('data.url', 'https://cloud-bill.test/setup/sl_1');
    $link = collect($this->sent)->first(fn (Request $r) => str_ends_with($r->url(), '/setup-links'));
    expect($link['type'])->toBe('card')->and($link['return_url'])->toBe('https://cloud-platform.test/billing/payment-methods?returned=payment-method');
    $this->postJson($this->base, ['type' => 'paypal'])->assertUnprocessable();
});

it('makes one the default and removes one; another account\'s is not found', function (): void {
    $this->postJson("{$this->base}/".PM_UPI.'/make-default')->assertOk()->assertJsonPath('data.is_default', true);
    expect(collect($this->sent)->first(fn (Request $r) => $r->method() === 'PATCH')['is_default'])->toBeTrue();
    $this->deleteJson("{$this->base}/".PM_UPI)->assertNoContent();
    expect(collect($this->sent)->contains(fn (Request $r) => str_ends_with($r->url(), '/'.PM_UPI.'/revoke')))->toBeTrue();

    $this->postJson("{$this->base}/".PM_OTHER.'/make-default')->assertNotFound();
    $this->deleteJson("{$this->base}/".PM_OTHER)->assertNotFound();
    expect(collect($this->sent)->contains(fn (Request $r) => str_contains($r->url(), PM_OTHER.'/revoke')))->toBeFalse();
});

it('lets billing viewers see methods but only billing managers change them', function (): void {
    $member = User::factory()->create()->fresh();
    Member::query()->create(['organization_id' => $this->org, 'user_id' => $member->id, 'role' => 'member']);
    $this->actingAs($member)->getJson($this->base)->assertForbidden();
    $this->actingAs($member)->postJson($this->base, ['type' => 'card'])->assertForbidden();
    $this->actingAs($member)->deleteJson("{$this->base}/".PM_CARD)->assertForbidden();
});
