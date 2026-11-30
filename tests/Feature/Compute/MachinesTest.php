<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Modules\Billing\CloudBill\CloudBillClient;
use Modules\Billing\Domain\BillingProfile;
use Modules\Catalog\Application\CatalogSync;
use Modules\Catalog\Domain\Extra;
use Modules\Catalog\Domain\Image;
use Modules\Catalog\Domain\Region;
use Modules\Catalog\Domain\Size;
use Modules\Compute\Domain\ComputeLimit;
use Modules\Compute\Domain\Machine;
use Modules\Infrastructure\Simulated\SimulatedCatalog;
use Modules\Infrastructure\Simulated\SimulatedCloudStack;
use Modules\Organizations\Domain\Member;

/* Machines (slice 3b) on the simulated CloudStack, billed through a fake CloudBill. */

const ED25519 = 'ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIIFfv/oHqPFRNCjeMmXpH9L9xcvNk5kHVo7vJHVttbqU ci@example';

beforeEach(function (): void {
    config(['cloudbill.key' => 'cbk_test_key', 'infrastructure.simulated.job_seconds' => 8]);
    app()->forgetInstance(CloudBillClient::class);
    app()->forgetInstance(SimulatedCloudStack::class);
    app(SimulatedCatalog::class)->seed();
    app(CatalogSync::class)->sync();
    Region::query()->update(['is_enabled' => true]);
    Image::query()->where('os_family', 'linux')->update(['is_enabled' => true]);
    foreach (['starter' => 'compute.vm.starter', 'standard' => 'compute.vm.standard', 'performance' => 'compute.vm.performance'] as $code => $offering) {
        Size::query()->where('code', $code)->update(['cloudbill_offering' => $offering, 'cloudbill_charge_type' => 'usage', 'cloudbill_meter' => 'compute.instance.hours', 'price_unit' => 'hour', 'is_enabled' => true]);
    }
    Extra::query()->where('code', 'public_ipv4')->update(['cloudbill_offering' => 'network.public_ip.v4', 'cloudbill_charge_type' => 'recurring', 'cloudbill_billing_cycle' => 'monthly', 'price_unit' => 'month', 'is_enabled' => true]);

    $this->ready = true;
    $this->sent = [];
    $this->cloudBillDown = false;
    Http::fake(function (Request $request) {
        $path = (string) parse_url($request->url(), PHP_URL_PATH);
        if ($this->cloudBillDown && ! str_contains($path, 'readiness')) {
            return Http::response(['code' => 'unavailable'], 503);
        }
        $this->sent[] = $request;

        return match (true) {
            str_ends_with($path, '/readiness') => Http::response(['data' => ['billing_account_id' => 'ba_1', 'ready_for_service' => $this->ready, 'reason' => $this->ready ? null : 'awaiting_top_up', 'version' => $this->ready ? 10 : 11]]),
            str_ends_with($path, '/pricing/quotes') => Http::response(['data' => ['currency' => 'INR', 'totals' => ['total' => ['amount' => '1395.00', 'currency' => 'INR']],
                'lines' => array_map(fn (array $i) => ['total' => ['amount' => $i['quantity'] === '730' ? '1095.00' : '1.50', 'currency' => 'INR']], $request['items'])]]),
            str_ends_with($path, '/subscriptions') => Http::response(['data' => ['id' => 'sub_1']], 201),
            str_contains($path, '/resource-types/') => Http::response(['data' => ['object' => 'resource_type']]),
            str_ends_with($path, '/catalog/mappings') => Http::response(['data' => ['object' => 'catalog_mapping']], 201),
            str_ends_with($path, '/resources') => Http::response(['data' => ['object' => 'billable_resource']], 201),
            str_ends_with($path, '/resource-events') => Http::response(['data' => ['object' => 'billable_resource', 'status' => 'terminated']]),
            default => Http::response(['code' => 'not_found'], 404),
        };
    });

    $this->owner = User::factory()->create()->fresh();
    $this->org = $this->actingAs($this->owner)->postJson('/api/v1/organizations', ['name' => 'Globex'])->json('data.id');
    BillingProfile::query()->create(['organization_id' => $this->org, 'setup_idempotency_key' => (string) Str::uuid(), 'currency' => 'INR', 'payment_model' => 'prepaid',
        'cloudbill_customer_id' => 'cus_1', 'cloudbill_billing_account_id' => 'ba_1', 'ready_for_service' => true, 'readiness_version' => 10]);
    $this->base = "/api/v1/organizations/{$this->org}";
    $this->key = $this->postJson("{$this->base}/ssh-keys", ['name' => 'laptop', 'public_key' => ED25519])->assertCreated()->json('data.id');
});

function order(array $overrides = []): array
{
    $mumbai = Region::query()->where('code', 'in-mum-1')->sole();

    return ['name' => 'web-prod-01', 'region_id' => $mumbai->id, 'image_id' => Image::query()->where('region_id', $mumbai->id)->where('name', 'Ubuntu 24.04 LTS')->value('id'),
        'size_id' => Size::query()->where('code', 'starter')->value('id'), 'ssh_key_id' => test()->key, 'public_ipv4' => true, ...$overrides];
}

/** @return list<string> "METHOD /path" of the CloudBill calls that change something */
function billingCalls(): array
{
    return array_values(array_map(fn (Request $r) => $r->method().' '.parse_url($r->url(), PHP_URL_PATH),
        array_filter(test()->sent, fn (Request $r) => $r->method() !== 'GET' && ! str_ends_with($r->url(), '/pricing/quotes'))));
}

it('creates a machine, bills it only once it runs, and stops billing when it is destroyed', function (): void {
    $machine = $this->postJson("{$this->base}/machines", order())->assertCreated()
        ->assertJsonPath('data.status', 'provisioning')->assertJsonPath('data.price.amount.amount', '1.50')->json('data');
    expect(billingCalls())->toBe([]);   // nothing billed while it is being built

    $this->travel(9)->seconds();
    $shown = $this->getJson("{$this->base}/machines/{$machine['id']}")->assertOk()->assertJsonPath('data.status', 'running')->json('data');
    expect($shown['public_ip'])->not->toBeNull()->and($shown['private_ip'])->not->toBeNull();
    expect(billingCalls())->toBe([
        'PUT /api/v1/resource-types/compute.instance', 'POST /api/v1/catalog/mappings', 'PUT /api/v1/resource-types/network.ip_address', 'POST /api/v1/catalog/mappings',
        'POST /api/v1/subscriptions', 'POST /api/v1/resources', 'POST /api/v1/resources',
    ]);
    $registered = collect($this->sent)->filter(fn (Request $r) => str_ends_with($r->url(), '/resources'))->values();
    expect($registered[0]['external_resource_type'])->toBe('compute.instance')->and($registered[0]['offering_reference'])->toBe('compute.vm.starter')
        ->and($registered[0]['customer_reference'])->toBe($this->org)->and($registered[0]['event_id'])->toBe("registered:compute.instance:{$machine['id']}")
        ->and($registered[1]['external_resource_type'])->toBe('network.ip_address')->and($registered[1]['offering_reference'])->toBe('network.public_ip.v4');
    $subscription = collect($this->sent)->first(fn (Request $r) => str_ends_with($r->url(), '/subscriptions'));
    expect($subscription['auto_attach_resources'])->toBeTrue()->and($subscription['billing_account_id'])->toBe('ba_1');

    // Stop and start: still billed (disk and address stay reserved), so nothing goes to CloudBill.
    $this->postJson("{$this->base}/machines/{$machine['id']}/stop")->assertOk()->assertJsonPath('data.status', 'stopping');
    $this->travel(9)->seconds();
    $this->getJson("{$this->base}/machines/{$machine['id']}")->assertJsonPath('data.status', 'stopped');
    $this->postJson("{$this->base}/machines/{$machine['id']}/reboot")->assertStatus(409);
    $this->postJson("{$this->base}/machines/{$machine['id']}/start")->assertOk();
    $this->travel(9)->seconds();
    $this->getJson("{$this->base}/machines/{$machine['id']}")->assertJsonPath('data.status', 'running');
    expect(billingCalls())->toHaveCount(7);

    $this->deleteJson("{$this->base}/machines/{$machine['id']}", ['confirm_name' => 'web-prod'])->assertUnprocessable()->assertJsonValidationErrors('confirm_name');
    $this->deleteJson("{$this->base}/machines/{$machine['id']}", ['confirm_name' => 'web-prod-01'])->assertOk()->assertJsonPath('data.status', 'destroying');
    $this->travel(9)->seconds();
    $events = $this->getJson("{$this->base}/machines/{$machine['id']}")->assertJsonPath('data.status', 'destroyed')->json('data.events');
    expect(array_slice(billingCalls(), 7))->toBe(['POST /api/v1/resource-events', 'POST /api/v1/resource-events'])
        ->and(collect($events)->map(fn ($e) => "{$e['action']}:{$e['outcome']}")->reverse()->values()->all())
        ->toBe(['create:requested', 'create:succeeded', 'stop:requested', 'stop:succeeded', 'start:requested', 'start:succeeded', 'destroy:requested', 'destroy:succeeded']);

    // The name is free again.
    $this->postJson("{$this->base}/machines", order())->assertCreated();
});

it('bills nothing for a deploy that fails, and says why', function (): void {
    app(SimulatedCloudStack::class)->failNext('deploy', 'Insufficient capacity in this zone.');
    $id = $this->postJson("{$this->base}/machines", order())->assertCreated()->json('data.id');
    $this->travel(9)->seconds();
    $this->getJson("{$this->base}/machines/{$id}")->assertJsonPath('data.status', 'failed')->assertJsonPath('data.failure_message', 'Insufficient capacity in this zone.');
    expect(billingCalls())->toBe([]);
});

it('finishes a registration CloudBill missed on the next sync, exactly once', function (): void {
    $id = $this->postJson("{$this->base}/machines", order(['public_ipv4' => false]))->assertCreated()->json('data.id');
    $this->cloudBillDown = true;
    $this->travel(9)->seconds();
    $this->getJson("{$this->base}/machines/{$id}")->assertJsonPath('data.status', 'running');
    expect(Machine::query()->find($id)->billed_at)->toBeNull();

    $this->cloudBillDown = false;
    $this->artisan('platform:machines:sync')->assertSuccessful();
    $this->artisan('platform:machines:sync')->assertSuccessful();
    expect(Machine::query()->find($id)->billed_at)->not->toBeNull()
        ->and(collect(billingCalls())->filter(fn ($c) => $c === 'POST /api/v1/resources')->count())->toBe(1);
});

it('keeps to the organization\'s limits and only builds when CloudBill says the account is ready', function (): void {
    ComputeLimit::query()->create(['organization_id' => $this->org, 'max_machines' => 2, 'max_vcpus' => 6]);
    $this->postJson("{$this->base}/machines", order(['name' => 'a', 'size_id' => Size::query()->where('code', 'standard')->value('id')]))->assertCreated();   // 4 vCPU
    $this->postJson("{$this->base}/machines", order(['name' => 'b', 'size_id' => Size::query()->where('code', 'performance')->value('id')]))
        ->assertUnprocessable()->assertJsonValidationErrors(['size_id' => '12 of your 6 vCPUs']);
    $this->postJson("{$this->base}/machines", order(['name' => 'a']))->assertUnprocessable()->assertJsonValidationErrors(['name' => 'already have a machine']);
    $this->postJson("{$this->base}/machines", order(['name' => 'b']))->assertCreated();
    $this->postJson("{$this->base}/machines", order(['name' => 'c']))->assertUnprocessable()->assertJsonValidationErrors(['size_id' => 'up to 2 machines']);
    $this->getJson("{$this->base}/machines")->assertJsonPath('limits.machines', 2)->assertJsonPath('limits.vcpus', 5);

    $this->ready = false;
    BillingProfile::query()->update(['ready_for_service' => false]);
    $this->postJson("{$this->base}/machines", order(['name' => 'd']))->assertStatus(409)->assertJsonPath('code', 'billing_not_ready');
});

it('refuses choices that are not offered and checks roles', function (): void {
    $pune = Region::query()->where('code', 'in-pnq-1')->sole();
    $this->postJson("{$this->base}/machines", order(['region_id' => $pune->id]))->assertUnprocessable()->assertJsonValidationErrors(['image_id' => 'not offered in the chosen region']);
    $this->postJson("{$this->base}/machines", order(['size_id' => Size::query()->where('code', 'memory')->value('id')]))->assertUnprocessable()->assertJsonValidationErrors('size_id');
    $this->postJson("{$this->base}/machines", order(['ssh_key_id' => null]))->assertUnprocessable()->assertJsonValidationErrors(['ssh_key_id' => 'SSH key']);
    $this->postJson("{$this->base}/machines", order(['name' => 'Web_01']))->assertUnprocessable()->assertJsonValidationErrors('name');

    $billing = User::factory()->create()->fresh();
    Member::query()->create(['organization_id' => $this->org, 'user_id' => $billing->id, 'role' => 'billing']);
    $this->actingAs($billing)->getJson("{$this->base}/machines")->assertOk();
    $this->actingAs($billing)->postJson("{$this->base}/machines", order())->assertForbidden();
    $this->actingAs(User::factory()->create()->fresh())->getJson("{$this->base}/machines")->assertNotFound();
});

it('estimates a month with CloudBill\'s own total', function (): void {
    $this->postJson("{$this->base}/machines/estimate", ['size_id' => Size::query()->where('code', 'starter')->value('id'), 'public_ipv4' => true])
        ->assertOk()->assertJsonPath('data.monthly_total.amount', '1395.00')->assertJsonPath('data.hours', 730);
    $quote = collect($this->sent)->last(fn (Request $r) => str_ends_with($r->url(), '/pricing/quotes'));
    expect(collect($quote['items'])->map(fn ($i) => "{$i['offering']}×{$i['quantity']}")->all())->toBe(['compute.vm.starter×730', 'network.public_ip.v4×1']);
});

it('keeps SSH keys checked, fingerprinted like ssh-keygen, and unique per organization', function (): void {
    $this->getJson("{$this->base}/ssh-keys")->assertOk()->assertJsonPath('data.0.fingerprint', 'SHA256:xTIm1cRHHgIQH9Y6We5xFAEUJBvIwQPfRnAkyhrpCXg')->assertJsonPath('data.0.type', 'ssh-ed25519');
    $this->postJson("{$this->base}/ssh-keys", ['name' => 'again', 'public_key' => ED25519])->assertUnprocessable()->assertJsonValidationErrors(['public_key' => 'already added']);
    $this->postJson("{$this->base}/ssh-keys", ['name' => 'oops', 'public_key' => "-----BEGIN OPENSSH PRIVATE KEY-----\nb3BlbnNzaC1rZXktdjEAAAAA\n-----END OPENSSH PRIVATE KEY-----"])
        ->assertUnprocessable()->assertJsonValidationErrors('public_key');
    $this->deleteJson("{$this->base}/ssh-keys/{$this->key}")->assertNoContent();
    $this->getJson("{$this->base}/ssh-keys")->assertJsonCount(0, 'data');
});
