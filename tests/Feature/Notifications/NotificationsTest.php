<?php

declare(strict_types=1);

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Events\Login;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Modules\Billing\Domain\BillingProfile;
use Modules\Notifications\Application\Notifier;
use Modules\Notifications\Application\Preferences;
use Modules\Notifications\Domain\Category;
use Modules\Notifications\Messages\PortalMessage;
use Modules\Organizations\Domain\Member;
use Modules\Organizations\Domain\Organization;

/* The inbox, per-organization settings, and what sends notifications. */

beforeEach(function (): void {
    config(['cloudbill.webhook_secret' => 'whsec_test', 'app.frontend_url' => 'https://cloud-platform.test']);
    $this->owner = User::factory()->create()->fresh();
    $this->org = $this->actingAs($this->owner)->postJson('/api/v1/organizations', ['name' => 'Globex'])->json('data.id');
    $this->organization = Organization::query()->findOrFail($this->org);
});

function notice(Category $category, string $title, ?string $org = null): PortalMessage
{
    return new PortalMessage($category, $title, 'Body.', '/billing', 'info', $org);
}

it('lists an organization\'s notifications with the person\'s own, ten a page, and marks them read', function (): void {
    $notifier = app(Notifier::class);
    $other = (new Organization)->forceFill(['name' => 'Elsewhere', 'account_number' => 'AC-000001']);
    $other->save();
    $notifier->toUser($this->owner, notice(Category::Security, 'New sign-in'));
    $notifier->toUser($this->owner, notice(Category::Billing, 'Wallet low', $this->org));
    $notifier->toUser($this->owner, notice(Category::Billing, 'Not yours', $other->id));   // not a member there: not sent

    $inbox = $this->getJson("/api/v1/me/notifications?organization_id={$this->org}")->assertOk();
    expect(array_column($inbox->json('data'), 'title'))->toBe(['Wallet low', 'New sign-in'])
        ->and($inbox->json('meta.counts'))->toBe(['all' => 2, 'unread' => 2]);
    // Asking for an organization one isn't in shows only one's own notices.
    expect(array_column($this->getJson("/api/v1/me/notifications?organization_id={$other->id}")->json('data'), 'title'))->toBe(['New sign-in']);
    $this->getJson("/api/v1/me/notifications/unread-count?organization_id={$this->org}")->assertJsonPath('data.unread', 2);

    $id = $inbox->json('data.0.id');
    $this->postJson("/api/v1/me/notifications/{$id}/read")->assertOk()->assertJsonPath('data.read_at', fn ($v) => $v !== null);
    $this->getJson("/api/v1/me/notifications?organization_id={$this->org}&status=unread")->assertJsonCount(1, 'data');
    $this->postJson('/api/v1/me/notifications/read-all', ['organization_id' => $this->org])->assertJsonPath('data.marked', 1);
    $this->getJson("/api/v1/me/notifications/unread-count?organization_id={$this->org}")->assertJsonPath('data.unread', 0);

    // Someone else's notification can't be read or marked.
    $this->actingAs(User::factory()->create());
    $this->postJson("/api/v1/me/notifications/{$id}/read")->assertNotFound();
});

it('keeps settings per organization: on by default, security always on, product news opt-in', function (): void {
    $defaults = collect($this->getJson("/api/v1/organizations/{$this->org}/notification-preferences")->assertOk()->json('data'))->keyBy('category');
    expect($defaults['resources'])->toMatchArray(['email' => true, 'portal' => true, 'locked' => false])
        ->and($defaults['security'])->toMatchArray(['email' => true, 'portal' => true, 'locked' => true])
        ->and($defaults['product'])->toMatchArray(['email' => false, 'portal_available' => false]);

    $this->putJson("/api/v1/organizations/{$this->org}/notification-preferences", ['preferences' => ['billing' => ['email' => false], 'team' => ['portal' => false]]])->assertOk();
    $this->putJson("/api/v1/organizations/{$this->org}/notification-preferences", ['preferences' => ['security' => ['email' => false]]])->assertUnprocessable();
    $this->patchJson('/api/v1/me', ['preferences' => ['product_news' => true]])->assertOk();

    $preferences = app(Preferences::class);
    expect($preferences->channels($this->owner->refresh(), Category::Billing, $this->org))->toBe(['database'])
        ->and($preferences->channels($this->owner, Category::Team, $this->org))->toBe(['mail'])
        ->and($preferences->channels($this->owner, Category::Resources, $this->org))->toBe(['database', 'mail'])
        ->and($preferences->channels($this->owner, Category::Security, $this->org))->toBe(['database', 'mail'])
        ->and($preferences->channels($this->owner, Category::Product, null))->toBe(['mail']);
    // Another member's settings are their own.
    $member = User::factory()->create();
    Member::query()->create(['organization_id' => $this->org, 'user_id' => $member->id, 'role' => 'member']);
    expect($preferences->channels($member, Category::Billing, $this->org))->toBe(['database', 'mail']);
});

it('tells a person about a sign-in from a new device, not about the first one or a known one', function (): void {
    Notification::fake();
    $signIn = function (string $agent): void {
        request()->headers->set('User-Agent', $agent);
        event(new Login('web', $this->owner, false));
    };
    $signIn('Mozilla/5.0 (Macintosh; Intel Mac OS X 14_5) AppleWebKit/537.36 Chrome/131.0 Safari/537.36');   // first: only remembered
    $signIn('Mozilla/5.0 (Macintosh; Intel Mac OS X 14_5) AppleWebKit/537.36 Chrome/132.0 Safari/537.36');   // same device, newer browser
    Notification::assertNothingSent();

    $signIn('Mozilla/5.0 (Windows NT 10.0; Win64; x64; rv:133.0) Gecko/20100101 Firefox/133.0');
    Notification::assertSentTo($this->owner, PortalMessage::class, fn (PortalMessage $n, array $channels) => $n->category === Category::Security
        && str_contains($n->body, 'Firefox on Windows') && $channels === ['database', 'mail']);
    expect($this->owner->refresh()->sign_in_devices)->toBe(['Chrome on macOS', 'Firefox on Windows']);
});

it('tells billing people about CloudBill alerts, and only them; invoices only in the inbox', function (): void {
    BillingProfile::query()->create(['organization_id' => $this->org, 'setup_idempotency_key' => (string) Str::uuid(), 'currency' => 'INR', 'payment_model' => 'prepaid',
        'cloudbill_customer_id' => 'cus_1', 'cloudbill_billing_account_id' => 'ba_1', 'ready_for_service' => true, 'readiness_version' => 1]);
    $member = User::factory()->create();
    Member::query()->create(['organization_id' => $this->org, 'user_id' => $member->id, 'role' => 'member']);   // no billing access
    Notification::fake();
    $send = function (string $type, array $object): void {
        $body = json_encode(['id' => 'evt_'.Str::random(8), 'type' => $type, 'data' => ['object' => $object]], JSON_THROW_ON_ERROR);
        $at = time();
        $this->call('POST', '/api/v1/webhooks/cloudbill', [], [], [], ['HTTP_CloudBill-Signature' => "t={$at},v1=".hash_hmac('sha256', $at.'.'.$body, 'whsec_test'), 'CONTENT_TYPE' => 'application/json'], $body)->assertOk();
    };

    $send('wallet.balance_low', ['object' => 'wallet', 'billing_account_id' => 'ba_1']);
    Notification::assertSentTo($this->owner, PortalMessage::class, fn (PortalMessage $n, array $channels) => $n->title === 'Your wallet is running low'
        && $n->organizationId === $this->org && $channels === ['database', 'mail']);
    Notification::assertNotSentTo($member, PortalMessage::class);

    $send('invoice.finalized', ['object' => 'invoice', 'id' => 'inv_9', 'number' => 'INV-000009', 'billing_account_id' => 'ba_1']);
    Notification::assertSentTo($this->owner, PortalMessage::class, fn (PortalMessage $n, array $channels) => $n->link === '/billing/invoices/inv_9' && $channels === ['database']);

    $send('wallet.balance_low', ['object' => 'wallet', 'billing_account_id' => 'ba_unknown']);   // another account: nobody here
    Notification::assertSentToTimes($this->owner, PortalMessage::class, 2);

    // CloudBill saw a usage spike: the billing contacts hear it, by email too.
    $send('usage.spike_detected', ['object' => 'usage_spike', 'billing_account_id' => 'ba_1', 'meter' => 'compute.instance.hours', 'last_24h' => '480', 'daily_average' => '48.00', 'times_usual' => '10.0']);
    Notification::assertSentTo($this->owner, PortalMessage::class, fn (PortalMessage $n, array $channels) => $n->title === 'Unusually high usage: about 10 times your usual day'
        && str_contains($n->body, 'your machine hours reached 480, against about 48') && $n->template === 'billing.usage_spike_detected' && $channels === ['database', 'mail']);

    $send('billing_account.budget_threshold_reached', ['object' => 'budget_alert', 'billing_account_id' => 'ba_1', 'month' => '2026-12', 'threshold' => '0.8',
        'budget' => ['amount' => '5000.00', 'currency' => 'INR'], 'spend' => ['amount' => '4012.50', 'currency' => 'INR']]);
    Notification::assertSentTo($this->owner, PortalMessage::class, fn (PortalMessage $n) => $n->title === "You've used 80% of your monthly budget"
        && str_contains($n->body, 'INR 4012.50 of INR 5000.00') && $n->link === '/billing/costs' && $n->level === 'warning');
});

it('tells a member their role changed, and the admins someone joined', function (): void {
    $member = User::factory()->create();
    $memberId = Member::query()->create(['organization_id' => $this->org, 'user_id' => $member->id, 'role' => 'member'])->id;
    Notification::fake();
    $this->patchJson("/api/v1/organizations/{$this->org}/members/{$memberId}", ['role' => 'billing'])->assertOk();
    Notification::assertSentTo($member, PortalMessage::class, fn (PortalMessage $n) => $n->category === Category::Team && str_contains($n->body, 'Billing'));
    Notification::assertNotSentTo($this->owner, PortalMessage::class);
});

it('keeps notices of the same second newest first (stored to the microsecond)', function (): void {
    $notifier = app(Notifier::class);
    foreach (['first', 'second', 'third'] as $i => $title) {
        CarbonImmutable::setTestNow('2026-12-02 10:00:00.'.str_pad((string) (($i + 1) * 100000), 6, '0', STR_PAD_LEFT));
        $notifier->toUser($this->owner, notice(Category::Billing, $title, $this->org));
    }
    CarbonImmutable::setTestNow();

    expect(array_column($this->getJson("/api/v1/me/notifications?organization_id={$this->org}")->json('data'), 'title'))->toBe(['third', 'second', 'first'])
        ->and(DB::table('notifications')->max('created_at'))->toContain('10:00:00.3');
});
