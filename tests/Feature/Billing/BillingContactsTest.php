<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Modules\Billing\CloudBill\CloudBillClient;
use Modules\Billing\Domain\BillingProfile;
use Modules\Organizations\Domain\Member;
use Modules\Organizations\Domain\Organization;

/* Billing contacts (C3b): who gets invoices, receipts and payment notices, against a fake CloudBill. */

const BC_PRIMARY = '00000000-0000-7000-8000-0000000000a1';
const BC_OPS = '00000000-0000-7000-8000-0000000000a2';
const BC_NEW = '00000000-0000-7000-8000-0000000000a3';

beforeEach(function (): void {
    config(['cloudbill.key' => 'cbk_test_key']);
    app()->forgetInstance(CloudBillClient::class);
    $this->sent = [];
    $this->contacts = [
        BC_OPS => ['id' => BC_OPS, 'name' => 'Ops', 'email' => 'ops@globex.in', 'phone' => null, 'roles' => ['technical'], 'is_primary' => false, 'status' => 'active'],
        BC_PRIMARY => ['id' => BC_PRIMARY, 'name' => 'Accounts', 'email' => 'accounts@globex.in', 'phone' => null, 'roles' => [], 'is_primary' => true, 'status' => 'active'],
        'old' => ['id' => 'old', 'name' => 'Gone', 'email' => 'gone@globex.in', 'phone' => null, 'roles' => ['billing'], 'is_primary' => false, 'status' => 'archived'],
    ];
    Http::fake(function (Request $request) {
        $this->sent[] = $request;
        $path = (string) parse_url($request->url(), PHP_URL_PATH);
        if (str_ends_with($path, '/customers/cus_1/contacts')) {
            return $request->method() === 'POST'
                ? Http::response(['data' => ['id' => BC_NEW, ...$request->data(), 'is_primary' => false, 'status' => 'active']], 201)
                : Http::response(['data' => array_values($this->contacts)]);
        }
        if (preg_match('#/customers/cus_1/contacts/([0-9a-f-]{36})$#', $path, $m) === 1 && isset($this->contacts[$m[1]])) {
            return Http::response(['data' => $request->method() === 'DELETE' ? [...$this->contacts[$m[1]], 'status' => 'archived'] : [...$this->contacts[$m[1]], ...$request->data()]]);
        }

        return Http::response(['code' => 'not_found'], 404);
    });
    $this->owner = User::factory()->create()->fresh();
    $this->org = $this->actingAs($this->owner)->postJson('/api/v1/organizations', ['name' => 'Globex Technologies'])->json('data.id');
    BillingProfile::for(Organization::query()->findOrFail($this->org))->forceFill(['cloudbill_customer_id' => 'cus_1', 'cloudbill_billing_account_id' => 'ba_1',
        'currency' => 'INR', 'payment_model' => 'prepaid'])->save();
    $this->base = "/api/v1/organizations/{$this->org}/billing-contacts";
});

it('lists active contacts, primary first, with who gets billing emails', function (): void {
    $list = $this->getJson($this->base)->assertOk()->json('data');
    expect(array_column($list, 'id'))->toBe([BC_PRIMARY, BC_OPS])
        ->and(array_column($list, 'billing_emails'))->toBe([true, false]);   // the primary always gets them
});

it('adds, changes and removes contacts, keeping roles it does not show', function (): void {
    $this->postJson($this->base, ['name' => 'Priya', 'email' => 'Priya@Globex.in', 'phone' => '+919820012345'])->assertCreated()->assertJsonPath('data.billing_emails', true);
    $created = collect($this->sent)->last(fn (Request $r) => $r->method() === 'POST');
    expect($created->data())->toMatchArray(['name' => 'Priya', 'email' => 'priya@globex.in', 'roles' => ['billing']])->and($created->hasHeader('Idempotency-Key'))->toBeTrue();

    $this->patchJson("{$this->base}/".BC_OPS, ['billing_emails' => true])->assertOk()->assertJsonPath('data.billing_emails', true);
    expect(collect($this->sent)->last()->data())->toBe(['roles' => ['technical', 'billing']]);
    $this->patchJson("{$this->base}/".BC_OPS, ['is_primary' => true])->assertOk();
    expect(collect($this->sent)->last()->data())->toBe(['is_primary' => true]);
    $this->patchJson("{$this->base}/".BC_OPS, ['is_primary' => false])->assertUnprocessable();

    $this->deleteJson("{$this->base}/".BC_PRIMARY)->assertConflict()->assertJsonPath('message', 'This is the primary contact. Make another contact primary first.');
    $this->deleteJson("{$this->base}/".BC_OPS)->assertNoContent();
    $this->deleteJson("{$this->base}/00000000-0000-7000-8000-0000000000ff")->assertNotFound();   // not this customer's
    $this->postJson($this->base, ['name' => 'Bad', 'email' => 'not-an-email', 'phone' => '98200'])->assertUnprocessable()->assertJsonValidationErrors(['email', 'phone']);
});

it('lets billing roles see them and only owners and billing members change them', function (): void {
    $member = User::factory()->create();
    Member::query()->create(['organization_id' => $this->org, 'user_id' => $member->id, 'role' => 'member']);
    $this->actingAs($member)->getJson($this->base)->assertForbidden();
    $this->postJson($this->base, ['name' => 'X', 'email' => 'x@globex.in'])->assertForbidden();
    expect(collect($this->sent)->filter(fn (Request $r) => $r->method() !== 'GET'))->toBeEmpty();
});
