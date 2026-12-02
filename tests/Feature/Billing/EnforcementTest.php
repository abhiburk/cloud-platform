<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Modules\Billing\Application\Enforcement;
use Modules\Billing\CloudBill\CloudBillClient;
use Modules\Billing\Contracts\MachinePower;
use Modules\Billing\Domain\BillingProfile;
use Modules\Billing\Domain\EnforcementDirective;

/* CloudBill's enforcement requests, carried out and reported back (machines through a fake MachinePower). */

beforeEach(function (): void {
    config(['cloudbill.key' => 'cbk_test_key', 'cloudbill.webhook_secret' => 'whsec_test']);
    app()->forgetInstance(CloudBillClient::class);
    $this->acks = [];
    $this->open = [];           // CloudBill's open directives, for the catch-up
    $this->ackStatus = 200;
    $this->cases = [];
    $this->cloudBillDown = false;
    Http::fake(function (Request $request) {
        $path = (string) parse_url($request->url(), PHP_URL_PATH);
        if (preg_match('#/enforcement-actions/([0-9a-f-]+)/acknowledge$#', $path, $m) === 1) {
            $this->acks[] = [$m[1], $request['result'], $request['message'] ?? null];

            return Http::response(['data' => ['id' => $m[1]]], $this->ackStatus);
        }

        if (str_ends_with($path, '/enforcement/accounts/ba_1')) {
            return $this->cloudBillDown ? Http::response(['code' => 'unavailable'], 503) : Http::response(['data' => ['object' => 'enforcement_state', 'open_cases' => $this->cases]]);
        }

        return str_ends_with($path, '/enforcement-actions')
            ? Http::response(['data' => $this->open, 'meta' => ['has_more' => false, 'next_cursor' => null]])
            : Http::response(['code' => 'not_found'], 404);
    });
    $this->power = new class implements MachinePower
    {
        public bool $stopped = true;

        public bool $started = true;

        /** @var list<string> */
        public array $calls = [];

        public function stopAll(string $organizationId): bool
        {
            $this->calls[] = "stop:{$organizationId}";

            return $this->stopped;
        }

        public function restartStopped(string $organizationId): bool
        {
            $this->calls[] = "start:{$organizationId}";

            return $this->started;
        }
    };
    app()->instance(MachinePower::class, $this->power);
    $this->owner = User::factory()->create()->fresh();
    $this->org = $this->actingAs($this->owner)->postJson('/api/v1/organizations', ['name' => 'Globex'])->json('data.id');
    BillingProfile::query()->create(['organization_id' => $this->org, 'setup_idempotency_key' => (string) Str::uuid(), 'currency' => 'INR', 'payment_model' => 'prepaid',
        'cloudbill_customer_id' => 'cus_1', 'cloudbill_billing_account_id' => 'ba_1', 'ready_for_service' => true, 'readiness_version' => 1]);
    $this->directive = fn (string $action, array $overrides = []): array => array_replace(['id' => (string) Str::uuid(), 'object' => 'enforcement_action', 'action' => $action,
        'scope' => 'billing_account', 'status' => 'requested', 'reason_code' => 'invoice_overdue', 'billing_account' => ['id' => 'ba_1', 'customer_external_id' => $this->org]], $overrides);
});

function profile(): BillingProfile
{
    return BillingProfile::query()->where('cloudbill_billing_account_id', 'ba_1')->sole();
}

it('restricts creating and starting until CloudBill lifts it, and reports each request done', function (): void {
    $restrict = ($this->directive)('restrict');
    app(Enforcement::class)->receive($restrict);

    expect($this->acks)->toBe([[$restrict['id'], 'accepted', null], [$restrict['id'], 'completed', null]])
        ->and(profile()->restricted_at)->not->toBeNull()->and(profile()->enforcement_reason)->toBe('invoice_overdue');
    $this->postJson("/api/v1/organizations/{$this->org}/virtual-machines", [])->assertStatus(409)->assertJsonPath('code', 'account_restricted')
        ->assertJsonPath('message', 'Your account is restricted because an invoice is overdue: pay it, so nothing new can be created or started. It is lifted on its own once that is settled.');
    expect($this->power->calls)->toBe([]);     // running machines keep running

    app(Enforcement::class)->receive(($this->directive)('lift_restriction'));
    expect(profile()->restricted_at)->toBeNull()->and(profile()->enforcement_reason)->toBeNull();
    $this->postJson("/api/v1/organizations/{$this->org}/virtual-machines", [])->assertStatus(422);   // past the gate: only the empty order is refused
});

it('suspends: in progress until every machine is stopped, then completed; resume starts them again', function (): void {
    $this->power->stopped = false;
    $suspend = ($this->directive)('suspend', ['reason_code' => 'wallet_negative_balance']);
    app(Enforcement::class)->receive($suspend);

    expect(array_column($this->acks, 1))->toBe(['accepted', 'in_progress'])
        ->and(EnforcementDirective::query()->findOrFail($suspend['id'])->status)->toBe('in_progress');
    $this->postJson("/api/v1/organizations/{$this->org}/virtual-machines", [])->assertStatus(409)->assertJsonPath('code', 'account_suspended');

    $this->artisan('platform:billing:enforcement')->assertSuccessful();     // still stopping
    expect(array_column($this->acks, 1))->toBe(['accepted', 'in_progress']);
    $this->power->stopped = true;
    $this->artisan('platform:billing:enforcement')->assertSuccessful();
    expect(array_column($this->acks, 1))->toBe(['accepted', 'in_progress', 'completed'])
        ->and($this->power->calls)->toBe(["stop:{$this->org}", "stop:{$this->org}", "stop:{$this->org}"]);

    app(Enforcement::class)->receive(($this->directive)('resume'));
    expect(profile()->suspended_at)->toBeNull()->and(end($this->power->calls))->toBe("start:{$this->org}")
        ->and(end($this->acks)[1])->toBe('completed');
});

it('reports machines that never stop as failed after two hours, and acts again when CloudBill retries', function (): void {
    $this->power->stopped = false;
    $suspend = ($this->directive)('suspend');
    app(Enforcement::class)->receive($suspend);
    $this->travel(121)->minutes();
    $this->artisan('platform:billing:enforcement')->assertSuccessful();
    expect(end($this->acks))->toBe([$suspend['id'], 'failed', 'Not every machine stopped.']);

    // CloudBill's retry: the same directive, requested again, now through the catch-up list.
    $this->power->stopped = true;
    $this->open = [$suspend];
    $this->artisan('platform:billing:enforcement')->assertSuccessful();
    expect(end($this->acks)[1])->toBe('completed')->and(EnforcementDirective::query()->findOrFail($suspend['id'])->status)->toBe('completed');
});

it('acts once, whether the request comes by webhook, again by webhook, or from the catch-up list', function (): void {
    $restrict = ($this->directive)('restrict');
    $body = fn (string $event) => json_encode(['id' => $event, 'type' => 'enforcement.action_requested', 'data' => ['object' => $restrict]], JSON_THROW_ON_ERROR);
    $post = function (string $json) {
        $at = time();

        return $this->call('POST', '/api/v1/webhooks/cloudbill', [], [], [], ['HTTP_CLOUDBILL_SIGNATURE' => "t={$at},v1=".hash_hmac('sha256', $at.'.'.$json, 'whsec_test'),
            'CONTENT_TYPE' => 'application/json'], $json);
    };
    $post($body('evt_1'))->assertOk();
    $post($body('evt_2'))->assertOk();      // CloudBill sent another event for the same directive
    $this->open = [$restrict];
    $this->artisan('platform:billing:enforcement')->assertSuccessful();

    expect($this->acks)->toBe([[$restrict['id'], 'accepted', null], [$restrict['id'], 'completed', null]])
        ->and($this->owner->notifications()->get()->map(fn ($n) => $n->data['title'])->all())->toContain('Your account is restricted');
});

it('rejects requests for an unknown account or a single resource, and ignores cancelled ones', function (): void {
    $unknown = ($this->directive)('suspend', ['billing_account' => ['id' => 'ba_other']]);
    $resource = ($this->directive)('suspend', ['scope' => 'resource', 'billing_account' => null]);
    $cancelled = ($this->directive)('suspend', ['status' => 'cancelled']);
    foreach ([$unknown, $resource, $cancelled] as $d) {
        app(Enforcement::class)->receive($d);
    }

    expect($this->acks)->toBe([[$unknown['id'], 'rejected', 'No organization in the portal has this billing account.'],
        [$resource['id'], 'rejected', 'No organization in the portal has this billing account.']])
        ->and($this->power->calls)->toBe([])->and(profile()->suspended_at)->toBeNull();
});

it('terminate stops everything and waits for staff: the portal deletes nothing', function (): void {
    $terminate = ($this->directive)('terminate');
    app(Enforcement::class)->receive($terminate);

    expect(array_column($this->acks, 1))->toBe(['accepted', 'in_progress'])
        ->and(EnforcementDirective::query()->findOrFail($terminate['id'])->status)->toBe('awaiting_staff')
        ->and(profile()->terminate_requested_at)->not->toBeNull()->and(profile()->suspended_at)->not->toBeNull();
    $this->artisan('platform:billing:enforcement')->assertSuccessful();
    expect($this->acks)->toHaveCount(2);    // nothing more until staff act
});

it('reports a request left half done (the process died) as failed, so CloudBill retries it', function (): void {
    EnforcementDirective::query()->create(['id' => $id = (string) Str::uuid(), 'organization_id' => $this->org, 'action' => 'restrict', 'status' => 'acting', 'received_at' => now()]);
    $this->travel(16)->minutes();
    $this->artisan('platform:billing:enforcement')->assertSuccessful();

    expect($this->acks)->toBe([[$id, 'failed', 'The portal stopped while carrying this out.']]);
});

it('tells every member where the account stands: at risk with the date, then restricted with what is next', function (): void {
    $status = fn () => $this->getJson("/api/v1/organizations/{$this->org}/billing/account-status")->assertOk()->json('data');
    expect($status())->toBe(['state' => 'active', 'reason' => null, 'since' => null, 'next' => null]);

    $this->cases = [['trigger' => 'invoice_overdue', 'status' => 'open', 'condition_started_at' => '2026-12-16T18:30:00.000000Z',
        'next_restriction' => ['action' => 'restrict', 'at' => '2026-12-23T18:30:00.000000Z']]];
    $this->travel(2)->minutes();    // past the minute's cache
    expect($status())->toBe(['state' => 'at_risk', 'reason' => 'invoice_overdue', 'since' => '2026-12-16T18:30:00.000000Z',
        'next' => ['action' => 'restrict', 'at' => '2026-12-23T18:30:00.000000Z']]);

    // The restriction carried out: shown at once (the cache is dropped), with the suspension ahead.
    $this->cases[0]['next_restriction'] = ['action' => 'suspend', 'at' => '2026-12-30T18:30:00.000000Z'];
    app(Enforcement::class)->receive(($this->directive)('restrict'));
    expect($status())->toMatchArray(['state' => 'restricted', 'reason' => 'invoice_overdue', 'next' => ['action' => 'suspend', 'at' => '2026-12-30T18:30:00.000000Z']]);

    // CloudBill unreachable: what is imposed still shows.
    $this->cloudBillDown = true;
    $this->travel(2)->minutes();
    expect($status())->toMatchArray(['state' => 'restricted', 'reason' => 'invoice_overdue', 'next' => null]);

    $outsider = User::factory()->create();
    $this->actingAs($outsider)->getJson("/api/v1/organizations/{$this->org}/billing/account-status")->assertNotFound();   // not a member: the organization is not revealed
});
