<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Modules\Billing\Application\Enforcement;
use Modules\Billing\CloudBill\CloudBillClient;
use Modules\Billing\Contracts\MachinePower;
use Modules\Billing\Contracts\ResourceTeardown;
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
    $this->remote = [];         // CloudBill's status of single directives, by id
    $this->cloudBillDown = false;
    Http::fake(function (Request $request) {
        $path = (string) parse_url($request->url(), PHP_URL_PATH);
        if (preg_match('#/enforcement-actions/([0-9a-f-]+)/acknowledge$#', $path, $m) === 1) {
            $this->acks[] = [$m[1], $request['result'], $request['message'] ?? null];

            return Http::response(['data' => ['id' => $m[1]]], $this->ackStatus);
        }

        if (preg_match('#/enforcement-actions/([0-9a-f-]+)$#', $path, $m) === 1) {
            return Http::response(['data' => ['id' => $m[1], 'status' => $this->remote[$m[1]] ?? 'in_progress']]);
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
    $this->teardown = new class implements ResourceTeardown
    {
        public bool $done = false;

        public int $calls = 0;

        public function tearDown(string $organizationId): bool
        {
            $this->calls++;

            return $this->done;
        }
    };
    app()->instance(ResourceTeardown::class, $this->teardown);
    $this->owner = User::factory()->create()->fresh();
    $this->org = $this->actingAs($this->owner)->postJson('/api/v1/organizations', ['name' => 'Globex'])->json('data.id');
    BillingProfile::query()->create(['organization_id' => $this->org, 'setup_idempotency_key' => (string) Str::uuid(), 'currency' => 'INR', 'payment_model' => 'prepaid',
        'cloudbill_customer_id' => 'cus_1', 'cloudbill_billing_account_id' => 'ba_1', 'ready_for_service' => true, 'readiness_version' => 1]);
    $this->directive = fn (string $action, array $overrides = []): array => array_replace(['id' => (string) Str::uuid(), 'object' => 'enforcement_action', 'action' => $action,
        'scope' => 'billing_account', 'status' => 'requested', 'reason_code' => 'invoice_overdue', 'billing_account' => ['id' => 'ba_1', 'customer_external_id' => $this->org]], $overrides);
});

/** @param  array<string, mixed>  $object */
function cloudBillEvent(string $id, string $type, array $object): TestResponse
{
    $json = json_encode(['id' => $id, 'type' => $type, 'data' => ['object' => $object]], JSON_THROW_ON_ERROR);
    $at = time();

    return test()->call('POST', '/api/v1/webhooks/cloudbill', [], [], [], ['HTTP_CLOUDBILL_SIGNATURE' => "t={$at},v1=".hash_hmac('sha256', $at.'.'.$json, 'whsec_test'),
        'CONTENT_TYPE' => 'application/json'], $json);
}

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
    // Carried out without any webhook (the catch-up path): the members are told all the same.
    expect($this->owner->notifications()->get()->map(fn ($n) => $n->data['title'])->all())->toContain('Your account is restricted', 'Your account is no longer restricted');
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
    cloudBillEvent('evt_1', 'enforcement.action_requested', $restrict)->assertOk();
    cloudBillEvent('evt_2', 'enforcement.action_requested', $restrict)->assertOk();      // CloudBill sent another event for the same directive
    $this->open = [$restrict];
    $this->artisan('platform:billing:enforcement')->assertSuccessful();

    expect($this->acks)->toBe([[$restrict['id'], 'accepted', null], [$restrict['id'], 'completed', null]])
        ->and($this->owner->notifications()->get()->map(fn ($n) => $n->data['title'])->all())->toBe(['Your account is restricted']);   // once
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

it('shows CloudBill\'s payment reminders in the inbox, linked to the invoice (CloudBill emailed them already)', function (): void {
    Mail::fake();
    $case = fn (int $late, int $in) => ['object' => 'dunning_case', 'billing_account_id' => 'ba_1', 'status' => 'open',
        'document' => ['type' => 'invoice', 'id' => 'inv-uuid-1', 'number' => 'INV/26-27/00001', 'due_date' => '2026-12-16'],
        'reminder' => ['step_no' => 1, 'action' => 'reminder', 'amount_due' => ['amount' => '4497.00', 'currency' => 'INR'], 'days_overdue' => $late, 'days_until_due' => $in, 'payment_id' => null]];
    cloudBillEvent('evt_r1', 'dunning.reminder_sent', $case(0, 4))->assertOk();
    cloudBillEvent('evt_r2', 'dunning.reminder_sent', $case(3, 0))->assertOk();
    cloudBillEvent('evt_r3', 'dunning.reminder_sent', $case(0, 1))->assertOk();     // on the due date itself

    $inbox = $this->owner->notifications()->reorder('created_at')->get()->map(fn ($n) => [$n->data['title'], $n->data['body'], $n->data['url'] ?? $n->data['link'] ?? null])->all();
    expect($inbox)->toBe([
        ['INV/26-27/00001 is due in 3 days', 'INR 4497.00 to pay by 2026-12-16.', '/billing/invoices/inv-uuid-1'],   // CloudBill's 4: until the 16th ends
        ['INV/26-27/00001 is overdue by 3 days', 'INR 4497.00 is still to pay. Pay it so your account is not restricted.', '/billing/invoices/inv-uuid-1'],
        ['INV/26-27/00001 is due today', 'INR 4497.00 to pay by 2026-12-16.', '/billing/invoices/inv-uuid-1'],
    ]);
    Mail::assertNothingSent();
});

it('carries out a termination only when staff delete everything, completed once nothing is left', function (): void {
    $terminate = ($this->directive)('terminate');
    app(Enforcement::class)->receive($terminate);
    $row = EnforcementDirective::query()->findOrFail($terminate['id']);
    expect($row->status)->toBe('awaiting_staff')->and($this->teardown->calls)->toBe(0);

    app(Enforcement::class)->tearDown($row, 'Ops');
    expect($row->refresh()->status)->toBe('deleting')->and(end($this->acks))->toBe([$terminate['id'], 'in_progress', 'Staff (Ops) are deleting every resource.']);
    $this->travel(3)->hours();      // no time limit while staff delete
    $this->artisan('platform:billing:enforcement')->assertSuccessful();
    expect($row->refresh()->status)->toBe('deleting');
    $this->teardown->done = true;
    $this->artisan('platform:billing:enforcement')->assertSuccessful();
    expect($row->refresh()->status)->toBe('completed')->and(end($this->acks))->toBe([$terminate['id'], 'completed', 'Every resource is deleted.']);

    app(Enforcement::class)->tearDown($row, 'Ops');     // finished: nothing more
    expect($this->teardown->calls)->toBe(3);
});

it('lets staff keep the organization: rejected, no longer closing, its machines start again', function (): void {
    $terminate = ($this->directive)('terminate');
    app(Enforcement::class)->receive($terminate);
    app(Enforcement::class)->keep(EnforcementDirective::query()->findOrFail($terminate['id']), 'Ops', 'Paid by bank transfer today.');

    expect(end($this->acks))->toBe([$terminate['id'], 'rejected', 'Staff (Ops) kept the organization: Paid by bank transfer today.'])
        ->and(profile()->terminate_requested_at)->toBeNull()->and(profile()->suspended_at)->toBeNull()->and(profile()->enforcement_reason)->toBeNull()
        ->and(end($this->power->calls))->toBe("start:{$this->org}");
});

it('keeps a suspension of CloudBill\'s own when a termination is let go, and lets go one CloudBill cancelled', function (): void {
    app(Enforcement::class)->receive(($this->directive)('suspend'));
    $terminate = ($this->directive)('terminate');
    app(Enforcement::class)->receive($terminate);
    $this->artisan('platform:billing:enforcement')->assertSuccessful();     // still waiting in CloudBill
    expect(profile()->terminate_requested_at)->not->toBeNull();

    $this->remote[$terminate['id']] = 'cancelled';
    $this->artisan('platform:billing:enforcement')->assertSuccessful();
    expect(EnforcementDirective::query()->findOrFail($terminate['id'])->status)->toBe('cancelled')
        ->and(profile()->terminate_requested_at)->toBeNull()->and(profile()->suspended_at)->not->toBeNull()   // the suspension still holds
        ->and($this->power->calls)->not->toContain("start:{$this->org}");
});
