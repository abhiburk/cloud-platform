<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Modules\Billing\CloudBill\CloudBillClient;
use Modules\Billing\Domain\BillingProfile;
use Modules\Organizations\Domain\Member;
use Modules\Organizations\Domain\Organization;

/* Payments and wallet history (B2), read from a fake CloudBill. */

beforeEach(function (): void {
    config(['cloudbill.key' => 'cbk_test_key']);
    app()->forgetInstance(CloudBillClient::class);
    $this->sent = [];
    $inr = fn (string $a) => ['amount' => $a, 'currency' => 'INR'];
    $payment = fn (string $id, string $account, array $allocations, string $status = 'succeeded') => ['id' => $id, 'billing_account_id' => $account, 'currency' => 'INR',
        'amount' => '1180.00', 'amount_unallocated' => '0.00', 'amount_refunded' => '0.00', 'method' => 'card', 'status' => $status, 'purpose' => 'invoice',
        'provider_reference' => 'pay_X', 'failure' => null, 'succeeded_at' => '2026-12-01T10:00:00Z', 'allocations' => $allocations];
    Http::fake(function (Request $request) use ($inr, $payment) {
        $this->sent[] = $request;
        $path = (string) parse_url($request->url(), PHP_URL_PATH);

        return match (true) {
            // By status (CloudBill filters): one failed card payment, one refund of 180.
            str_ends_with($path, '/api/v1/payments') && ($request->data()['status'] ?? null) === 'failed' => Http::response(['data' => [[...$payment('p_f', 'ba_1', [], 'failed'), 'succeeded_at' => null, 'created_at' => now()->subDay()->toIso8601ZuluString()]], 'meta' => ['has_more' => false]]),
            str_ends_with($path, '/api/v1/payments') && ($request->data()['status'] ?? null) === 'refunded' => Http::response(['data' => [[...$payment('p_r', 'ba_1', []), 'amount_refunded' => '180.00']], 'meta' => ['has_more' => false]]),
            str_ends_with($path, '/api/v1/payments') => Http::response(['data' => [
                $payment('p_2', 'ba_1', [['invoice_id' => 'inv_1', 'debit_note_id' => null, 'wallet_id' => null, 'amount' => '1180.00']]),
                $payment('p_1', 'ba_1', [['invoice_id' => null, 'debit_note_id' => null, 'wallet_id' => 'w_1', 'amount' => '1180.00']]),
                $payment('p_x', 'ba_other', []),   // a filter CloudBill ignored must never leak it
            ], 'meta' => ['has_more' => true, 'next_cursor' => 'c2']]),
            str_ends_with($path, '/api/v1/invoices') => Http::response(['data' => [['id' => 'inv_1', 'number' => 'INV/26-27/00007', 'billing_account_id' => 'ba_1']], 'meta' => ['has_more' => false]]),
            str_ends_with($path, '/billing-accounts/ba_1/wallet/transactions') => Http::response(['data' => [
                ['id' => 't_2', 'type' => 'charge', 'amount' => $inr('-12.30'), 'balance_after' => $inr('1987.70'), 'reason' => 'Prepaid charges up to 2026-12-01T11:00Z', 'occurred_at' => '2026-12-01T11:00:30Z'],
                ['id' => 't_1', 'type' => 'top_up', 'amount' => $inr('2000.00'), 'balance_after' => $inr('2000.00'), 'reason' => 'Top-up', 'occurred_at' => '2026-11-30T14:52:40Z'],
            ], 'meta' => ['has_more' => false, 'next_cursor' => null]]),
            // CloudBill ADR-0062: what an hourly charge paid for, and the trial credit's uses.
            str_ends_with($path, '/billing-accounts/ba_1/charge-cycles') => Http::response(['data' => [['id' => 'cc_1', 'cycle_at' => '2026-12-01T11:00:00.000000Z', 'wallet_transaction_id' => 't_2',
                'charged' => $inr('512.30'), 'promotional' => $inr('500.00'), 'cash' => $inr('12.30'),
                'items' => [['description' => 'web-01: Business support', 'amount' => $inr('500.00')], ['description' => 'web-01 — compute.instance.hours usage', 'amount' => $inr('12.30')]]]],
                'meta' => ['has_more' => false]]),
            str_ends_with($path, '/billing-accounts/ba_1/promotional-credits') => Http::response(['data' => [['id' => 'pc_1', 'currency' => 'INR', 'kind' => 'trial', 'amount' => '500.00',
                'remaining' => '0.00', 'reason' => 'Trial credit', 'status' => 'exhausted', 'expires_at' => '2026-12-14T10:00:00.000000+00:00',
                'uses' => [['amount' => '500.00', 'used_at' => '2026-12-01T11:00:30.000000+00:00', 'charge_key' => 'charge_cycle:2026-12-01T11:00Z', 'invoice_id' => null]]]]]),
            default => Http::response(['code' => 'not_found'], 404),
        };
    });
    $this->owner = User::factory()->create()->fresh();
    $this->org = $this->actingAs($this->owner)->postJson('/api/v1/organizations', ['name' => 'Globex Technologies'])->json('data.id');
    BillingProfile::for(Organization::query()->findOrFail($this->org))->forceFill(['cloudbill_customer_id' => 'cus_1', 'cloudbill_billing_account_id' => 'ba_1',
        'currency' => 'INR', 'payment_model' => 'prepaid'])->save();
    $this->base = "/api/v1/organizations/{$this->org}";
});

it('lists the account\'s payments newest first with what each paid, never another account\'s', function (): void {
    $page = $this->getJson("{$this->base}/payments")->assertOk()->json();
    expect(array_column($page['data'], 'id'))->toBe(['p_2', 'p_1'])->and($page['next_cursor'])->toBe('c2')
        ->and($page['data'][0]['applied_to'][0])->toMatchArray(['kind' => 'invoice', 'invoice_id' => 'inv_1', 'invoice_number' => 'INV/26-27/00007'])
        ->and($page['data'][1]['applied_to'][0]['kind'])->toBe('wallet')
        ->and($page['data'][0]['amount'])->toBe(['amount' => '1180.00', 'currency' => 'INR']);
    $call = collect($this->sent)->first(fn (Request $r) => str_ends_with((string) parse_url($r->url(), PHP_URL_PATH), '/payments'));
    expect($call['billing_account_id'])->toBe('ba_1')->and($call['sort'])->toBe('-id');
    $this->getJson("{$this->base}/payments?cursor=c2")->assertOk();
    expect(collect($this->sent)->last(fn (Request $r) => str_ends_with((string) parse_url($r->url(), PHP_URL_PATH), '/payments'))['cursor'])->toBe('c2');
});

it('shows the wallet history with the balance after each movement', function (): void {
    $rows = $this->getJson("{$this->base}/wallet-transactions")->assertOk()->json('data');
    expect($rows[0])->toMatchArray(['type' => 'charge', 'amount' => ['amount' => '-12.30', 'currency' => 'INR'], 'balance_after' => ['amount' => '1987.70', 'currency' => 'INR']])
        ->and($rows[1]['type'])->toBe('top_up');
});

it('keeps payments and wallet history to members with billing access', function (): void {
    $member = User::factory()->create()->fresh();
    Member::query()->create(['organization_id' => $this->org, 'user_id' => $member->id, 'role' => 'member']);
    $this->actingAs($member)->getJson("{$this->base}/payments")->assertForbidden();
    $this->actingAs($member)->getJson("{$this->base}/wallet-transactions")->assertForbidden();
    $this->actingAs(User::factory()->create()->fresh())->getJson("{$this->base}/payments")->assertNotFound();
});

it('totals the payments page: paid this month, the last payment, failures and refunds; filters by status', function (): void {
    $this->travelTo(now()->parse('2026-12-02T09:00:00Z'));
    $this->getJson("{$this->base}/payments/summary?timezone=Asia/Kolkata")->assertOk()
        ->assertJsonPath('data.paid_this_month', ['amount' => '2360.00', 'currency' => 'INR'])->assertJsonPath('data.paid_this_month_count', 2)
        ->assertJsonPath('data.last.id', 'p_2')->assertJsonPath('data.failed_30_days', 1)->assertJsonPath('data.refunded.amount', '180.00');
    $this->getJson("{$this->base}/payments?status=failed")->assertOk()->assertJsonPath('data.0.id', 'p_f');
    expect(collect($this->sent)->last(fn (Request $r) => str_ends_with((string) parse_url($r->url(), PHP_URL_PATH), '/payments'))['status'])->toBe('failed');
    $this->getJson("{$this->base}/payments?status=lost")->assertUnprocessable();
});

it('says what an hourly charge paid for, and where the trial credit went', function (): void {
    $this->getJson("{$this->base}/wallet-transactions/01a23a60-0000-7000-8000-000000000001/breakdown")->assertOk()
        ->assertJsonPath('data.promotional', ['amount' => '500.00', 'currency' => 'INR'])->assertJsonPath('data.cash', ['amount' => '12.30', 'currency' => 'INR'])
        ->assertJsonPath('data.items.0.description', 'web-01: Business support');
    $call = collect($this->sent)->last(fn (Request $r) => str_ends_with((string) parse_url($r->url(), PHP_URL_PATH), '/charge-cycles'));
    expect($call['wallet_transaction_id'])->toBe('01a23a60-0000-7000-8000-000000000001');

    $credit = $this->getJson("{$this->base}/trial-credits")->assertOk()->json('data.0');
    expect($credit)->toMatchArray(['kind' => 'trial', 'amount' => ['amount' => '500.00', 'currency' => 'INR'], 'remaining' => ['amount' => '0.00', 'currency' => 'INR']])
        ->and($credit['uses'][0]['amount'])->toBe(['amount' => '500.00', 'currency' => 'INR'])
        ->and(collect($credit['uses'][0]['items'])->pluck('description')->all())->toBe(['web-01: Business support', 'web-01 — compute.instance.hours usage']);

    $member = User::factory()->create();
    Member::query()->create(['organization_id' => $this->org, 'user_id' => $member->id, 'role' => 'member']);
    $this->actingAs($member)->getJson("{$this->base}/trial-credits")->assertForbidden();
});
