<?php

declare(strict_types=1);

use App\Models\PersonalAccessToken;
use App\Models\User;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Modules\Billing\Application\OrganizationClosure;
use Modules\Billing\CloudBill\CloudBillClient;
use Modules\Billing\Domain\BillingProfile;
use Modules\Catalog\Application\CatalogSync;
use Modules\Infrastructure\Simulated\SimulatedCatalog;
use Modules\Notifications\Messages\PortalMessage;
use Modules\Organizations\Domain\Member;
use Modules\Organizations\Domain\Organization;

/* C5: closing an organization (grace period, staff refund, CloudBill close) and deleting one's account. */

beforeEach(function (): void {
    config(['cloudbill.key' => 'cbk_test_key']);
    app()->forgetInstance(CloudBillClient::class);
    $this->sent = [];
    $this->wallet = '0.00';
    $this->open = [];
    Http::fake(function (Request $request) {
        $this->sent[] = $request->method().' '.parse_url($request->url(), PHP_URL_PATH);
        $path = (string) parse_url($request->url(), PHP_URL_PATH);

        return match (true) {
            str_ends_with($path, '/api/v1/debit-notes') => Http::response(['data' => $this->debitNotes ?? []]),
            str_ends_with($path, '/credit') => Http::response(['data' => ['payment_model' => 'prepaid', 'currency' => 'INR', 'wallet' => ['available' => ['amount' => $this->wallet, 'currency' => 'INR']]]]),
            str_ends_with($path, '/wallet') => Http::response(['data' => ['currency' => 'INR', 'low_balance_threshold' => null]]),
            str_ends_with($path, '/settings') => Http::response(['data' => ['settings' => []]]),
            str_ends_with($path, '/billing-accounts/ba_1') => Http::response(['data' => ['id' => 'ba_1', 'currency' => 'INR', 'timezone' => 'Asia/Kolkata']]),
            str_ends_with($path, '/pricing/currencies') => Http::response(['data' => [['currency' => 'INR', 'status' => 'active']]]),
            str_ends_with($path, '/billing-setup/options') => Http::response(['data' => ['payment_models' => ['prepaid'], 'default_legal_entity' => true, 'countries' => []]]),
            str_ends_with($path, '/invoices') => Http::response(['data' => $this->open, 'next_cursor' => null]),
            str_ends_with($path, '/wallet/final-refund') => (function () {
                $this->wallet = '0.00';

                return Http::response(['data' => ['object' => 'final_refund', 'refunded' => ['amount' => '250.00', 'currency' => 'INR'], 'remaining' => ['amount' => '0.00', 'currency' => 'INR']]], 201);
            })(),
            str_ends_with($path, '/close') => Http::response(['data' => ['object' => 'billing_account', 'status' => 'closed']]),
            default => Http::response(['code' => 'not_found'], 404),
        };
    });
    $this->owner = User::factory()->create()->fresh();
    $this->org = $this->actingAs($this->owner)->postJson('/api/v1/organizations', ['name' => 'Globex'])->json('data.id');
    BillingProfile::query()->create(['organization_id' => $this->org, 'setup_idempotency_key' => (string) Str::uuid(), 'currency' => 'INR', 'payment_model' => 'prepaid',
        'cloudbill_customer_id' => 'cus_1', 'cloudbill_billing_account_id' => 'ba_1', 'ready_for_service' => true, 'readiness_version' => 1]);
    $this->closure = "/api/v1/organizations/{$this->org}/closure";
    $this->member = User::factory()->create();
    Member::query()->create(['organization_id' => $this->org, 'user_id' => $this->member->id, 'role' => 'member']);
});

it('closes an organization after the grace period, cancellable until then, only when nothing is left', function (): void {
    Notification::fake();
    $this->open = [['id' => 'inv_1', 'billing_account_id' => 'ba_1', 'status' => 'open', 'currency' => 'INR', 'amount_due' => ['amount' => '118.00', 'currency' => 'INR']]];
    $this->postJson($this->closure, ['confirm_name' => 'Globex'])->assertConflict()->assertJsonPath('message', 'Pay what is due first.');
    $this->open = [];
    // An unpaid debit note is due too.
    $this->debitNotes = [['id' => 'dn_1', 'billing_account_id' => 'ba_1', 'status' => 'open', 'currency' => 'INR', 'amount_due' => '59.00']];
    $this->postJson($this->closure, ['confirm_name' => 'Globex'])->assertConflict()->assertJsonPath('message', 'Pay what is due first.');
    $this->debitNotes = [];
    $this->postJson($this->closure, ['confirm_name' => 'globex'])->assertUnprocessable()->assertJsonValidationErrors('confirm_name');
    $this->actingAs($this->member)->postJson($this->closure, ['confirm_name' => 'Globex'])->assertForbidden();

    $this->actingAs($this->owner)->postJson($this->closure, ['confirm_name' => 'Globex'])->assertOk()->assertJsonPath('data.closes_at', fn ($v) => $v !== null);
    Notification::assertSentTo($this->member, PortalMessage::class, fn (PortalMessage $n) => str_contains($n->title, 'will close'));
    $this->getJson("/api/v1/organizations/{$this->org}")->assertJsonPath('data.closes_at', fn ($v) => $v !== null);
    // While closing, nothing new can be created.
    $this->postJson("/api/v1/organizations/{$this->org}/virtual-machines", [])->assertStatus(409)->assertJsonPath('code', 'organization_closing');

    $this->deleteJson($this->closure)->assertOk()->assertJsonPath('data.closes_at', null);
    $this->postJson($this->closure, ['confirm_name' => 'Globex'])->assertOk();
    $this->travel(6)->days();
    app(OrganizationClosure::class)->run();
    expect(Organization::query()->findOrFail($this->org)->closed_at)->toBeNull();   // not yet

    $this->travel(2)->days();
    PersonalAccessToken::query()->forceCreate(['tokenable_type' => (new User)->getMorphClass(), 'tokenable_id' => $this->member->id, 'name' => 't', 'token' => hash('sha256', 'x'), 'organization_id' => $this->org]);
    app(OrganizationClosure::class)->run();
    $organization = Organization::query()->findOrFail($this->org);
    expect($organization->closed_at)->not->toBeNull()->and($organization->billing_closed_at)->not->toBeNull()   // empty wallet: CloudBill closed at once
        ->and(Member::query()->where('organization_id', $this->org)->count())->toBe(0)
        ->and(PersonalAccessToken::query()->where('organization_id', $this->org)->count())->toBe(0)
        ->and($this->sent)->toContain('POST /api/v1/billing-accounts/ba_1/close');
    $this->getJson("/api/v1/organizations/{$this->org}")->assertNotFound();
});

it('keeps the billing account open until staff refund the wallet, then closes it', function (): void {
    $this->wallet = '250.00';
    $this->postJson($this->closure, ['confirm_name' => 'Globex'])->assertOk()->assertJsonPath('data.wallet.amount', '250.00');
    $this->travel(8)->days();
    app(OrganizationClosure::class)->run();
    $organization = Organization::query()->findOrFail($this->org);
    expect($organization->closed_at)->not->toBeNull()->and($organization->billing_closed_at)->toBeNull()
        ->and($this->sent)->not->toContain('POST /api/v1/billing-accounts/ba_1/close');

    app(OrganizationClosure::class)->refundWallet($organization, 'Priya');
    app(OrganizationClosure::class)->run();
    expect($organization->refresh()->billing_closed_at)->not->toBeNull()->and($organization->final_refund['refunded']['amount'])->toBe('250.00');
});

it('keeps an organization open while it has a live resource, even one made during the grace period', function (): void {
    Notification::fake();
    $this->postJson($this->closure, ['confirm_name' => 'Globex'])->assertOk();
    app(SimulatedCatalog::class)->seed();
    app(CatalogSync::class)->sync();
    DB::table('volumes')->insert(['id' => (string) Str::uuid(), 'organization_id' => $this->org, 'project_id' => DB::table('projects')->where('organization_id', $this->org)->value('id'),
        'name' => 'late-data', 'region_id' => DB::table('catalog_regions')->value('id'), 'size_gb' => 10, 'billing_cycle' => 'hourly', 'price_reference' => '{}', 'status' => 'available',
        'created_at' => now(), 'updated_at' => now()]);
    $this->travel(8)->days();
    app(OrganizationClosure::class)->run();
    $organization = Organization::query()->findOrFail($this->org);
    expect($organization->closed_at)->toBeNull()->and($organization->isClosing())->toBeFalse()
        ->and(Member::query()->where('organization_id', $this->org)->count())->toBe(2);
    Notification::assertSentTo($this->owner, PortalMessage::class, fn (PortalMessage $n) => str_contains($n->title, 'was not closed') && str_contains($n->body, '1 resource'));
});

it('lets people delete their account unless they own an open organization', function (): void {
    Notification::fake();
    $this->getJson('/api/v1/me/deletion')->assertJsonPath('data.owned_organizations', ['Globex']);
    $this->json('DELETE', '/api/v1/me', ['password' => 'password'])->assertUnprocessable()->assertJsonValidationErrors('account');

    $this->actingAs($this->member);
    $this->deleteJson('/api/v1/me', ['password' => 'wrong'])->assertUnprocessable()->assertJsonValidationErrors('password');
    $old = $this->member->email;
    $this->deleteJson('/api/v1/me', ['password' => 'password'])->assertNoContent();
    $gone = $this->member->refresh();
    expect($gone->name)->toBe('Deleted user')->and($gone->email)->toEndWith('@deleted.invalid')->and($gone->deleted_at)->not->toBeNull()
        ->and(Member::query()->where('user_id', $gone->id)->exists())->toBeFalse();
    Notification::assertSentOnDemand(PortalMessage::class, fn (PortalMessage $n, array $channels, object $notifiable) => $notifiable->routes['mail'] === $old);
    app('auth')->forgetGuards();
    $this->flushSession();
    $this->postJson('/auth/login', ['email' => $old, 'password' => 'password'])->assertUnprocessable();   // the old address no longer signs in
});

it('emails the owner a one-click link that cancels closing, only signed and only until the closing date', function (): void {
    Notification::fake();
    $this->postJson($this->closure, ['confirm_name' => 'Globex'])->assertOk();
    $link = null;
    Notification::assertSentTo($this->owner, PortalMessage::class, function (PortalMessage $n) use (&$link): bool {
        $link = $n->emailAction[1] ?? null;

        return $n->emailAction !== null && $n->emailAction[0] === 'Cancel closing' && $n->link === '/organization/settings/close';   // the inbox opens settings
    });
    Notification::assertSentTo($this->member, PortalMessage::class, fn (PortalMessage $n) => $n->emailAction === null);
    expect($link)->toStartWith("/organizations/{$this->org}/closure/cancel?");

    $this->app["auth"]->forgetGuards();   // opened from the email: no session needed
    $this->get("/organizations/{$this->org}/closure/cancel?expires=9999999999&signature=forged")->assertForbidden();
    $this->get((string) $link)->assertRedirect('/organization/settings/close?closing=cancelled');
    expect(Organization::query()->findOrFail($this->org)->isClosing())->toBeFalse();

    // An old link, after closing again: expired at that closing date.
    $this->actingAs($this->owner)->postJson($this->closure, ['confirm_name' => 'Globex'])->assertOk();
    $this->travel(8)->days();
    $this->get((string) $link)->assertForbidden();
});
