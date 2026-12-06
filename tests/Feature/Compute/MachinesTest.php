<?php

declare(strict_types=1);

use App\Models\User;
use App\Support\OrganizationTeardown;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Modules\Billing\Application\BillableResources;
use Modules\Billing\Application\Enforcement;
use Modules\Billing\Application\Spend;
use Modules\Billing\CloudBill\CloudBillClient;
use Modules\Billing\Domain\BillingProfile;
use Modules\Catalog\Domain\Extra;
use Modules\Catalog\Domain\Image;
use Modules\Catalog\Domain\NetworkOffering;
use Modules\Catalog\Domain\OperatingSystem;
use Modules\Catalog\Domain\PlanTier;
use Modules\Catalog\Domain\ProductOffering;
use Modules\Catalog\Domain\Region;
use Modules\Catalog\Domain\Size;
use Modules\Catalog\Domain\VolumePlan;
use Modules\Compute\Application\MachineAddons;
use Modules\Compute\Application\MachineAlerts;
use Modules\Compute\Application\MachineBackups;
use Modules\Compute\Application\MachineBandwidth;
use Modules\Compute\Application\UserData;
use Modules\Compute\Domain\AutoscaleGroup;
use Modules\Compute\Domain\AutoscaleMember;
use Modules\Compute\Domain\Machine;
use Modules\Compute\Domain\MachineAddon;
use Modules\Compute\Domain\MachineStatus;
use Modules\Infrastructure\Simulated\SimulatedCatalog;
use Modules\Infrastructure\Simulated\SimulatedCloudStack;
use Modules\Marketplace\Application\AccountServices;
use Modules\Marketplace\Application\Apps;
use Modules\Marketplace\Application\OneTimeServices;
use Modules\Marketplace\Domain\App;
use Modules\Marketplace\Domain\ServiceOrder;
use Modules\Marketplace\Domain\ServiceSubscription;
use Modules\Network\Application\Networks;
use Modules\Network\Domain\Network;
use Modules\Network\Domain\SecurityGroup;
use Modules\Network\Domain\Vpc;
use Modules\Notifications\Messages\PortalMessage;
use Modules\Organizations\Domain\Member;
use Modules\Quotas\Application\Quotas;
use Modules\Quotas\Domain\QuotaTier;
use Modules\Storage\Domain\Volume;

/* Machines (slice 3b) on the simulated CloudStack, billed through a fake CloudBill. */

const ED25519 = 'ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIIFfv/oHqPFRNCjeMmXpH9L9xcvNk5kHVo7vJHVttbqU ci@example';

beforeEach(function (): void {
    config(['cloudbill.key' => 'cbk_test_key', 'infrastructure.simulated.job_seconds' => 8]);
    app()->forgetInstance(CloudBillClient::class);
    app()->forgetInstance(SimulatedCloudStack::class);
    app(SimulatedCatalog::class)->seed();
    importCatalog();
    Region::query()->update(['is_enabled' => true]);
    Image::query()->where('os_family', 'linux')->update(['is_enabled' => true]);
    foreach (['starter' => 'cloud.compute.plan.starter', 'standard' => 'cloud.compute.plan.standard', 'performance' => 'cloud.compute.plan.performance'] as $code => $offering) {
        Size::query()->where('code', $code)->update(['cloudbill_offering' => $offering, 'cloudbill_charge_type' => 'usage', 'cloudbill_meter' => 'compute.instance.hours', 'price_unit' => 'hour', 'is_enabled' => true]);
    }
    Extra::query()->where('code', 'public_ipv4')->update(['cloudbill_offering' => 'cloud.network.ipv4', 'cloudbill_charge_type' => 'usage', 'cloudbill_meter' => 'network.ip_address.hours',
        'price_unit' => 'hour', 'term_offering' => 'cloud.network.ipv4', 'is_enabled' => true]);
    Size::query()->where('code', 'starter')->update(['term_offering' => 'cloud.compute.plan.starter']);
    $licence = Extra::query()->where('code', 'licence_windows_server')->sole();
    $licence->update(['cloudbill_offering' => 'cloud.licence.windows_server', 'cloudbill_charge_type' => 'usage', 'cloudbill_meter' => 'license.os.hours', 'price_unit' => 'hour',
        'term_offering' => 'cloud.licence.windows_server', 'quantity_basis' => 'vcpu', 'is_enabled' => true]);
    Image::query()->where('os_family', 'windows')->update(['licence_extra_id' => $licence->id, 'is_enabled' => true]);
    NetworkOffering::query()->where('code', 'isolated-standard')->update(['cloudbill_offering' => 'cloud.network.type.isolated-standard', 'cloudbill_charge_type' => 'usage',
        'cloudbill_meter' => 'network.network.hours', 'price_unit' => 'hour', 'term_offering' => 'cloud.network.type.isolated-standard', 'is_enabled' => true]);
    Extra::query()->where('code', 'block_storage_ssd')->update(['cloudbill_offering' => 'cloud.storage.class.block_storage_ssd', 'cloudbill_charge_type' => 'usage', 'cloudbill_meter' => 'storage.volume.hours',
        'price_unit' => 'hour', 'term_offering' => 'cloud.storage.class.block_storage_ssd', 'is_enabled' => true]);
    Extra::query()->where('code', 'volume_snapshot')->update(['cloudbill_offering' => 'cloud.storage.snapshot', 'cloudbill_charge_type' => 'usage', 'cloudbill_meter' => 'storage.snapshot.hours',
        'price_unit' => 'hour', 'is_enabled' => true]);

    // CloudBill's rates by offering and cycle ('' = hourly usage). The IPv4 has no annual price. Lines are rate × quantity.
    $this->rates = ['cloud.compute.plan.starter|' => '1.50', 'cloud.compute.plan.standard|' => '6.00', 'cloud.compute.plan.performance|' => '12.00',
        'cloud.compute.plan.starter|monthly' => '999.00', 'cloud.compute.plan.starter|annual' => '10990.00',
        'cloud.network.ipv4|' => '0.41', 'cloud.network.ipv4|monthly' => '300.00',
        'cloud.network.type.isolated-standard|' => '0.80', 'cloud.network.type.isolated-standard|monthly' => '499.00', 'cloud.network.type.isolated-standard|annual' => '4990.00',
        'cloud.storage.class.block_storage_ssd|' => '0.011', 'cloud.storage.snapshot|' => '0.002', 'cloud.storage.class.block_storage_ssd|monthly' => '8.00', 'cloud.storage.class.block_storage_ssd|annual' => '80.00',
        'cloud.licence.windows_server|' => '0.40', 'cloud.licence.windows_server|monthly' => '250.00', 'cloud.licence.windows_server|annual' => '2500.00'];
    $this->wallet = '20000.00';

    $this->ready = true;
    $this->sent = [];
    $this->cycles = [];
    $this->cloudBillDown = false;
    $this->eventsDown = false;
    Http::fake(function (Request $request) {
        $path = (string) parse_url($request->url(), PHP_URL_PATH);
        if (($this->cloudBillDown && ! str_contains($path, 'readiness')) || ($this->eventsDown && str_ends_with($path, '/resource-events'))) {
            return Http::response(['code' => 'unavailable'], 503);
        }
        $this->sent[] = $request;

        return match (true) {
            str_ends_with($path, '/readiness') => Http::response(['data' => ['billing_account_id' => 'ba_1', 'ready_for_service' => $this->ready, 'reason' => $this->ready ? null : 'awaiting_top_up', 'version' => $this->ready ? 10 : 11]]),
            // Coupons: LAUNCH20 takes 20 % off recurring lines (CloudBill's engine, simplified); anything else is unknown.
            str_ends_with($path, '/coupons/check') => strtoupper((string) $request['code']) === 'LAUNCH20'
                ? Http::response(['data' => ['coupon_code' => 'LAUNCH20', 'currency' => 'INR', 'discount' => ['name' => 'Launch 20%', 'kind' => 'percentage', 'percent_off' => '0.2', 'duration' => 'once'],
                    'total_discount' => ['amount' => number_format(array_sum(array_map(fn ($l) => $l['line_type'] === 'recurring' ? (float) $l['amount'] * 0.2 : 0, (array) ($request['lines'] ?? []))), 2, '.', ''), 'currency' => 'INR']]])
                : Http::response(['code' => 'coupon_invalid', 'title' => 'Unknown'], 422),
            str_ends_with($path, '/billing-accounts/ba_1/coupons') => Http::response(['data' => ['object' => 'discount_application', 'discount' => ['name' => 'Launch 20%']]], 201),
            str_ends_with($path, '/pricing/quotes') => (function () use ($request) {
                $lines = [];
                $total = '0';
                foreach ($request['items'] as $i) {
                    $rate = $this->rates[$i['offering'].'|'.($i['billing_cycle'] ?? '')] ?? null;
                    if ($rate === null) {
                        return Http::response(['code' => 'validation_failed', 'title' => 'No price', 'errors' => [['field' => 'items.0.billing_cycle', 'message' => 'Not priced.']]], 422);
                    }
                    $lines[] = ['total' => ['amount' => bcmul($rate, $i['quantity'], 2), 'currency' => 'INR']];
                    $total = bcadd($total, bcmul($rate, $i['quantity'], 2), 2);
                    // Yearly, paid monthly: CloudBill's 12 instalments (the fake: equal twelfths).
                    if (isset($i['commitment'])) {
                        $year = bcmul($rate, $i['quantity'], 2);
                        $months = ['annual' => 12, 'triennial' => 36, 'semiannual' => 6][$i['billing_cycle']] ?? 12;
                        $commitments[] = ['code' => $i['commitment'], 'total' => ['amount' => $year, 'currency' => 'INR'],
                            'collection' => ['installments' => array_fill(0, $months, ['amount' => ['amount' => bcdiv($year, (string) $months, 2), 'currency' => 'INR']])]];
                    }
                }

                return Http::response(['data' => ['currency' => 'INR', 'lines' => $lines, 'totals' => ['total' => ['amount' => $total, 'currency' => 'INR']], 'commitments' => $commitments ?? []]]);
            })(),
            str_ends_with($path, '/credit') => Http::response(['data' => ['payment_model' => 'prepaid', 'currency' => 'INR', 'over_limit' => false,
                'wallet' => ['available' => ['amount' => $this->wallet, 'currency' => 'INR'], 'cash' => ['amount' => $this->wallet, 'currency' => 'INR'], 'reserved' => ['amount' => '0.00', 'currency' => 'INR']]]]),
            str_ends_with($path, '/wallet') => Http::response(['data' => ['currency' => 'INR', 'low_balance_threshold' => null]]),
            str_ends_with($path, '/billing-setup/options') => Http::response(['data' => ['payment_models' => ['prepaid'], 'default_legal_entity' => true, 'countries' => []]]),
            str_ends_with($path, '/pricing/currencies') => Http::response(['data' => [['currency' => 'INR', 'status' => 'active']]]),
            str_ends_with($path, '/settings') => Http::response(['data' => ['settings' => ['billing_accounts.ready_minimum_balance' => ['INR' => '500.00']]]]),
            str_ends_with($path, '/subscriptions') => Http::response(['data' => ['id' => 'sub_1']], 201),
            str_ends_with($path, '/subscriptions/sub_1/charges') => Http::response(['data' => ['id' => 'chg_'.substr(md5((string) $request['external_reference']), 0, 8), 'object' => 'subscription_charge']], 201),
            // Staff's commitments in CloudBill: the starter machine's and the network's yearly prices, paid monthly.
            str_ends_with($path, '/changes/preview') => Http::response(['data' => ['object' => 'subscription_change', 'commitments' => [['total' => ['amount' => '13490.00', 'currency' => 'INR'],
                'installments' => [['status' => 'invoiced', 'amount' => ['amount' => '832.49', 'currency' => 'INR']], ['status' => 'scheduled', 'amount' => ['amount' => '1150.69', 'currency' => 'INR']]]]]]]),
            str_ends_with($path, '/pricing/commitment-definitions') => Http::response(['data' => array_map(fn (string $offering) => ['code' => "{$offering}.monthly", 'status' => 'active',
                'commitment_type' => 'fixed_term', 'offering' => $offering, 'entitlement_cycle' => 'annual', 'term' => ['unit' => 'year', 'count' => 1],
                'collection' => ['mode' => 'installments', 'installment_template' => 'monthly-12'], 'downgrade' => 'keep_commitment', 'early_termination' => 'remaining_installments',
                'early_termination_percent' => null], ['cloud.compute.plan.starter', 'cloud.network.type.isolated-standard', 'cloud.compute.plan.c2-4', 'cloud.compute.plan.c4-8'])
                + ($this->cycles === [] ? [] : [99 => ['code' => 'cloud.compute.plan.starter.3y', 'status' => 'active', 'commitment_type' => 'fixed_term', 'offering' => 'cloud.compute.plan.starter',
                    'entitlement_cycle' => 'triennial', 'term' => ['unit' => 'year', 'count' => 3], 'collection' => ['mode' => 'installments'], 'downgrade' => 'keep_commitment',
                    'early_termination' => 'remaining_installments', 'early_termination_percent' => null]])]),
            // CloudBill's billing cycles (empty: the standard monthly and annual).
            str_ends_with($path, '/pricing/billing-cycles') => Http::response(['data' => $this->cycles]),
            str_contains($path, '/resource-types/') => Http::response(['data' => ['object' => 'resource_type']]),
            // The platform's services and meters exist (CatalogPublisher); no mapping yet, so each type is mapped.
            (bool) preg_match('#/catalog/(services|meters)/[^/]+$#', $path) => Http::response(['data' => ['object' => 'catalog_item']]),
            $request->method() === 'GET' && str_ends_with($path, '/catalog/mappings') => Http::response(['data' => [], 'meta' => ['has_more' => false]]),
            str_ends_with($path, '/catalog/mappings') => Http::response(['data' => ['object' => 'catalog_mapping']], 201),
            str_ends_with($path, '/resources') => Http::response(['data' => ['object' => 'billable_resource']], 201),
            str_ends_with($path, '/resource-events') => Http::response(['data' => ['object' => 'billable_resource', 'status' => 'terminated']]),
            str_ends_with($path, '/usage-events') => Http::response(['data' => ['object' => 'usage_event_receipt', 'status' => 'accepted', 'event_id' => $request['event_id']]], 202),
            str_ends_with($path, '/unbilled-charges') => Http::response(['data' => ['currency' => 'INR', 'total' => ['amount' => '0.00', 'currency' => 'INR'], 'other' => ['amount' => '0.00', 'currency' => 'INR'], 'resources' => []]]),
            str_ends_with($path, '/terms') => Http::response(['data' => ['object' => 'list', 'data' => $this->terms ?? []]]),
            str_ends_with($path, '/acknowledge') => Http::response(['data' => ['object' => 'enforcement_action']]),
            str_ends_with($path, '/enforcement-actions') => Http::response(['data' => [], 'meta' => ['has_more' => false]]),
            default => Http::response(['code' => 'not_found'], 404),
        };
    });

    $this->owner = User::factory()->create()->fresh();
    $this->org = $this->actingAs($this->owner)->postJson('/api/v1/organizations', ['name' => 'Globex'])->json('data.id');
    BillingProfile::query()->create(['organization_id' => $this->org, 'setup_idempotency_key' => (string) Str::uuid(), 'currency' => 'INR', 'payment_model' => 'prepaid',
        'cloudbill_customer_id' => 'cus_1', 'cloudbill_billing_account_id' => 'ba_1', 'ready_for_service' => true, 'readiness_version' => 10]);
    $this->base = "/api/v1/organizations/{$this->org}";
    app(Quotas::class)->assignTier($this->org, QuotaTier::query()->where('code', 'standard')->sole());   // the limits these tests were written for
    $this->key = $this->postJson("{$this->base}/ssh-keys", ['name' => 'laptop', 'public_key' => ED25519])->assertCreated()->json('data.id');
});

/** @param  array<string, int>  $limits  this organization's own limits (quota overrides) */
function limits(array $limits): void
{
    foreach ($limits as $resource => $limit) {
        app(Quotas::class)->setOverride(test()->org, $resource, null, $limit);
    }
}

function order(array $overrides = []): array
{
    $mumbai = Region::query()->where('code', 'in-mum-1')->sole();

    return ['name' => 'web-prod-01', 'region_id' => $mumbai->id, 'image_id' => Image::query()->where('name', 'Ubuntu 24.04 LTS')->value('id'),
        'size_id' => Size::query()->where('code', 'starter')->value('id'), 'ssh_key_id' => test()->key, 'public_ipv4' => true, ...$overrides];
}

/** @return list<string> "METHOD /path" of the CloudBill calls that change something */
function billingCalls(): array
{
    return array_values(array_map(fn (Request $r) => $r->method().' '.parse_url($r->url(), PHP_URL_PATH),
        array_filter(test()->sent, fn (Request $r) => $r->method() !== 'GET' && ! str_ends_with($r->url(), '/pricing/quotes'))));
}

it('creates a machine, bills it only once it runs, and stops billing when it is destroyed', function (): void {
    $machine = $this->postJson("{$this->base}/virtual-machines", order())->assertCreated()
        ->assertJsonPath('data.status', 'provisioning')->assertJsonPath('data.price.amount.amount', '1.50')->json('data');
    expect(billingCalls())->toBe([]);   // nothing billed while it is being built

    $this->travel(9)->seconds();
    $shown = $this->getJson("{$this->base}/virtual-machines/{$machine['id']}")->assertOk()->assertJsonPath('data.status', 'running')->json('data');
    expect($shown['public_ip'])->toBeNull()->and($shown['private_ip'])->not->toBeNull();   // its IP is being acquired on its network
    $this->travel(9)->seconds();
    $shown = $this->getJson("{$this->base}/virtual-machines/{$machine['id']}")->assertOk()->json('data');
    expect($shown['public_ip'])->toStartWith('103.21.58.')->and($shown['public_ip_id'])->not->toBeNull();
    // The person who created it hears it is ready (inbox and email).
    expect($this->owner->notifications()->get()->map(fn ($n) => $n->data['title'])->all())->toBe(["{$machine['name']} is ready"]);
    // The page shows the region's flag and its OS's icon: the built-in one, or one staff uploaded for the OS.
    expect($shown['region']['country_code'])->toBeNull()->and($shown['image']['icon_url'])->toEndWith('/images/os/ubuntu.svg');
    Region::query()->update(['country_code' => 'IN']);
    OperatingSystem::query()->where('name', 'Ubuntu')->update(['icon_path' => 'image-icons/ubuntu.png']);
    $this->getJson("{$this->base}/virtual-machines/{$machine['id']}")->assertJsonPath('data.region.country_code', 'IN')
        ->assertJsonPath('data.image.icon_url', Storage::disk('public')->url('image-icons/ubuntu.png'));
    $setUp = [...array_map(fn (string $t) => "PUT /api/v1/resource-types/{$t}", array_keys(BillableResources::TYPES)), ...array_fill(0, count(BillableResources::TYPES), 'POST /api/v1/catalog/mappings')];
    expect(billingCalls())->toBe([...$setUp, 'POST /api/v1/subscriptions', 'POST /api/v1/resources', 'POST /api/v1/resources', 'POST /api/v1/resources',
    ]);
    $registered = collect($this->sent)->filter(fn (Request $r) => str_ends_with($r->url(), '/resources'))->keyBy(fn (Request $r) => $r['external_resource_type']);
    expect($registered['compute.instance']['offering_reference'])->toBe('cloud.compute.plan.starter')
        ->and($registered['compute.instance']['customer_reference'])->toBe($this->org)->and($registered['compute.instance']['event_id'])->toBe("registered:compute.instance:{$machine['id']}")
        ->and($registered['network.ip_address']['offering_reference'])->toBe('cloud.network.ipv4')
        ->and($registered['network.ip_address']->data())->not->toHaveKey('billing_cycle')   // an hourly machine's address is hourly too
        ->and($registered['network.network']['offering_reference'])->toBe('cloud.network.type.isolated-standard');   // its default network, implemented by it
    $subscription = collect($this->sent)->first(fn (Request $r) => str_ends_with($r->url(), '/subscriptions'));
    expect($subscription['auto_attach_resources'])->toBeTrue()->and($subscription['billing_account_id'])->toBe('ba_1');

    // Stop and start: still billed (disk and address stay reserved), so nothing goes to CloudBill.
    $this->postJson("{$this->base}/virtual-machines/{$machine['id']}/stop")->assertOk()->assertJsonPath('data.status', 'stopping');
    $this->travel(9)->seconds();
    $this->getJson("{$this->base}/virtual-machines/{$machine['id']}")->assertJsonPath('data.status', 'stopped');
    $this->postJson("{$this->base}/virtual-machines/{$machine['id']}/reboot")->assertStatus(409);
    $this->postJson("{$this->base}/virtual-machines/{$machine['id']}/start")->assertOk();
    $this->travel(9)->seconds();
    $this->getJson("{$this->base}/virtual-machines/{$machine['id']}")->assertJsonPath('data.status', 'running');
    expect(billingCalls())->toHaveCount(count($setUp) + 4);   // the setup, then the machine, its IPv4, its boot disk and the subscription

    $this->deleteJson("{$this->base}/virtual-machines/{$machine['id']}", ['confirm_name' => 'web-prod'])->assertUnprocessable()->assertJsonValidationErrors('confirm_name');
    $this->deleteJson("{$this->base}/virtual-machines/{$machine['id']}", ['confirm_name' => 'web-prod-01'])->assertOk()->assertJsonPath('data.status', 'destroying');
    $this->travel(9)->seconds();
    $events = $this->getJson("{$this->base}/virtual-machines/{$machine['id']}")->assertJsonPath('data.status', 'destroyed')->json('data.events');
    expect(array_slice(billingCalls(), count($setUp) + 4))->toBe(['POST /api/v1/resource-events', 'POST /api/v1/resource-events'])
        ->and(collect($events)->map(fn ($e) => "{$e['action']}:{$e['outcome']}")->reverse()->values()->all())
        ->toBe(['create:requested', 'create:succeeded', 'stop:requested', 'stop:succeeded', 'start:requested', 'start:succeeded', 'destroy:requested', 'destroy:succeeded']);

    // The name is free again.
    $this->postJson("{$this->base}/virtual-machines", order())->assertCreated();
});

it('follows a machine started or stopped outside the portal', function (): void {
    $id = $this->postJson("{$this->base}/virtual-machines", order())->assertCreated()->json('data.id');
    $this->travel(9)->seconds();
    $this->getJson("{$this->base}/virtual-machines/{$id}")->assertJsonPath('data.status', 'running');
    $vm = Machine::query()->findOrFail($id)->provider_vm_id;

    // Stopped in the cloud's console: the minute sync notices (each machine every 2 minutes) and says so.
    DB::table('sim_virtual_machines')->where('id', $vm)->update(['state' => 'Stopped']);
    $this->travel(3)->minutes();
    $this->artisan('platform:machines:sync')->assertSuccessful();
    $events = $this->getJson("{$this->base}/virtual-machines/{$id}")->assertJsonPath('data.status', 'stopped')->json('data.events');
    expect($events[0]['action'].':'.$events[0]['message'])->toBe('stop:Outside the portal (in the cloud)');

    // Started there again; Start in the portal just catches up (no error, nothing asked of the cloud).
    DB::table('sim_virtual_machines')->where('id', $vm)->update(['state' => 'Running']);
    $this->postJson("{$this->base}/virtual-machines/{$id}/start")->assertOk()->assertJsonPath('data.status', 'running')->assertJsonPath('data.failure_message', null);
});

it('bills nothing for a deploy that fails, and says why', function (): void {
    app(SimulatedCloudStack::class)->failNext('deploy', 'Insufficient capacity in this zone.');
    $id = $this->postJson("{$this->base}/virtual-machines", order())->assertCreated()->json('data.id');
    $this->travel(9)->seconds();
    $this->getJson("{$this->base}/virtual-machines/{$id}")->assertJsonPath('data.status', 'failed')->assertJsonPath('data.failure_message', 'Insufficient capacity in this zone.');
    expect(billingCalls())->toBe([]);
});

it('finishes a registration CloudBill missed on the next sync, exactly once', function (): void {
    $id = $this->postJson("{$this->base}/virtual-machines", order(['public_ipv4' => false]))->assertCreated()->json('data.id');
    $this->cloudBillDown = true;
    $this->travel(9)->seconds();
    $this->getJson("{$this->base}/virtual-machines/{$id}")->assertJsonPath('data.status', 'running');
    expect(Machine::query()->find($id)->billed_at)->toBeNull();

    $this->cloudBillDown = false;
    $this->artisan('platform:machines:sync')->assertSuccessful();
    $this->artisan('platform:machines:sync')->assertSuccessful();
    expect(Machine::query()->find($id)->billed_at)->not->toBeNull()
        ->and(collect(billingCalls())->filter(fn ($c) => $c === 'POST /api/v1/resources')->count())->toBe(1);
});

it('keeps to the organization\'s limits and only builds when CloudBill says the account is ready', function (): void {
    limits(['compute.machines' => 2, 'compute.vcpus' => 6]);
    $this->postJson("{$this->base}/virtual-machines", order(['name' => 'a', 'size_id' => Size::query()->where('code', 'standard')->value('id')]))->assertCreated();   // 4 vCPU
    $this->postJson("{$this->base}/virtual-machines", order(['name' => 'b', 'size_id' => Size::query()->where('code', 'performance')->value('id')]))
        ->assertUnprocessable()->assertJsonValidationErrors(['size_id' => "12 of your organization's 6 vCPUs"]);
    $this->postJson("{$this->base}/virtual-machines", order(['name' => 'a']))->assertUnprocessable()->assertJsonValidationErrors(['name' => 'already has a machine']);
    $this->postJson("{$this->base}/virtual-machines", order(['name' => 'b']))->assertCreated();
    $this->postJson("{$this->base}/virtual-machines", order(['name' => 'c']))->assertUnprocessable()->assertJsonValidationErrors(['size_id' => "3 of your organization's 2 machines"]);
    $this->getJson("{$this->base}/virtual-machines")->assertJsonPath('limits.machines', 2)->assertJsonPath('limits.vcpus', 5);

    $this->ready = false;
    BillingProfile::query()->update(['ready_for_service' => false]);
    $this->postJson("{$this->base}/virtual-machines", order(['name' => 'd']))->assertStatus(409)->assertJsonPath('code', 'billing_not_ready');
});

it('refuses choices that are not offered and checks roles', function (): void {
    $pune = Region::query()->where('code', 'in-pnq-1')->sole();
    // An image without a template in the region (docs/ADMIN_PLAN.md S3c) can't be used there.
    ProductOffering::query()->where('product_type', ProductOffering::IMAGE)->where('region_id', $pune->id)->where('product_id', Image::query()->where('name', 'Ubuntu 24.04 LTS')->value('id'))->delete();
    $this->postJson("{$this->base}/virtual-machines", order(['region_id' => $pune->id]))->assertUnprocessable()->assertJsonValidationErrors(['image_id' => 'not offered in the chosen region']);
    $this->postJson("{$this->base}/virtual-machines", order(['size_id' => Size::query()->where('code', 'memory')->value('id')]))->assertUnprocessable()->assertJsonValidationErrors('size_id');
    // A plan without a compute offering in the region (docs/ADMIN_PLAN.md S3a) is neither listed there nor deployable.
    $mumbai = Region::query()->where('code', 'in-mum-1')->sole();
    ProductOffering::query()->where('product_id', Size::query()->where('code', 'standard')->value('id'))->where('region_id', $mumbai->id)->delete();
    expect(collect($this->getJson("{$this->base}/catalog")->json('data.sizes'))->firstWhere('code', 'standard')['region_ids'] ?? [])->not->toContain($mumbai->id);
    $this->postJson("{$this->base}/virtual-machines", order(['size_id' => Size::query()->where('code', 'standard')->value('id')]))->assertUnprocessable()
        ->assertJsonValidationErrors(['size_id' => 'not available in']);
    $this->postJson("{$this->base}/virtual-machines", order(['ssh_key_id' => null]))->assertUnprocessable()->assertJsonValidationErrors(['ssh_key_id' => 'SSH key']);
    $this->postJson("{$this->base}/virtual-machines", order(['name' => 'Web_01']))->assertUnprocessable()->assertJsonValidationErrors('name');

    $billing = User::factory()->create()->fresh();
    Member::query()->create(['organization_id' => $this->org, 'user_id' => $billing->id, 'role' => 'billing']);
    $this->actingAs($billing)->getJson("{$this->base}/virtual-machines")->assertOk();
    $this->actingAs($billing)->postJson("{$this->base}/virtual-machines", order())->assertForbidden();
    $this->actingAs(User::factory()->create()->fresh())->getJson("{$this->base}/virtual-machines")->assertNotFound();
});

it('estimates a month with CloudBill\'s own total', function (): void {
    $this->postJson("{$this->base}/virtual-machines/estimate", ['size_id' => Size::query()->where('code', 'starter')->value('id'), 'public_ipv4' => true])
        ->assertOk()->assertJsonPath('data.total.amount', '1394.30')->assertJsonPath('data.hours', 730)->assertJsonPath('data.wallet_covers', null);
    $quote = collect($this->sent)->last(fn (Request $r) => str_ends_with($r->url(), '/pricing/quotes'));
    expect(collect($quote['items'])->map(fn ($i) => "{$i['offering']}×{$i['quantity']}")->all())->toBe(['cloud.compute.plan.starter×730', 'cloud.network.ipv4×730']);

    // A year upfront: the machine's year and the IPv4's month (it has no annual price, so it stays monthly).
    $this->postJson("{$this->base}/virtual-machines/estimate", ['size_id' => Size::query()->where('code', 'starter')->value('id'), 'public_ipv4' => true, 'billing_cycle' => 'annual'])
        ->assertOk()->assertJsonPath('data.total.amount', '11290.00')->assertJsonPath('data.period', 'year')->assertJsonPath('data.wallet_covers', true);
});

it('keeps SSH keys checked, fingerprinted like ssh-keygen, and unique per organization', function (): void {
    $this->getJson("{$this->base}/ssh-keys")->assertOk()->assertJsonPath('data.0.fingerprint', 'SHA256:xTIm1cRHHgIQH9Y6We5xFAEUJBvIwQPfRnAkyhrpCXg')->assertJsonPath('data.0.type', 'ssh-ed25519');
    $this->postJson("{$this->base}/ssh-keys", ['name' => 'again', 'public_key' => ED25519])->assertUnprocessable()->assertJsonValidationErrors(['public_key' => 'already added']);
    $this->postJson("{$this->base}/ssh-keys", ['name' => 'oops', 'public_key' => "-----BEGIN OPENSSH PRIVATE KEY-----\nb3BlbnNzaC1rZXktdjEAAAAA\n-----END OPENSSH PRIVATE KEY-----"])
        ->assertUnprocessable()->assertJsonValidationErrors('public_key');
    $this->deleteJson("{$this->base}/ssh-keys/{$this->key}")->assertNoContent();
    $this->getJson("{$this->base}/ssh-keys")->assertJsonCount(0, 'data');
});

it('sells a fixed term upfront from the wallet, with the options following the term where CloudBill prices it', function (): void {
    $this->wallet = '10000.00';
    $this->postJson("{$this->base}/virtual-machines", order(['billing_cycle' => 'annual']))->assertUnprocessable()
        ->assertJsonValidationErrors(['billing_cycle' => 'charged upfront: INR 16280.00 plus tax']);   // machine + IPv4 month + its new network's year
    $this->postJson("{$this->base}/virtual-machines", order(['billing_cycle' => 'annual', 'size_id' => Size::query()->where('code', 'standard')->value('id')]))
        ->assertUnprocessable()->assertJsonValidationErrors(['billing_cycle' => 'not offered Yearly']);

    $this->wallet = '20000.00';
    $id = $this->postJson("{$this->base}/virtual-machines", order(['billing_cycle' => 'annual']))->assertCreated()->assertJsonPath('data.billing_cycle', 'annual')
        ->assertJsonPath('data.price.amount.amount', '10990.00')->assertJsonPath('data.price.unit', 'year')->json('data.id');
    $this->travel(9)->seconds();
    $this->getJson("{$this->base}/virtual-machines/{$id}")->assertJsonPath('data.status', 'running');
    $registered = collect($this->sent)->filter(fn (Request $r) => str_ends_with($r->url(), '/resources'))->keyBy(fn (Request $r) => $r['external_resource_type']);
    expect($registered['compute.instance']['offering_reference'])->toBe('cloud.compute.plan.starter')->and($registered['compute.instance']['billing_cycle'])->toBe('annual')
        ->and($registered['network.ip_address']['offering_reference'])->toBe('cloud.network.ipv4')->and($registered['network.ip_address']['billing_cycle'])->toBe('monthly');
});

it('creates a Windows machine with its licence and a one-time Administrator password', function (): void {
    $mumbai = Region::query()->where('code', 'in-mum-1')->sole();
    $windows = Image::query()->where('name', 'Windows Server 2022')->sole();
    $catalog = $this->getJson("{$this->base}/catalog")->json('data');
    $licence = collect($catalog['images'])->firstWhere('os_family', 'windows')['licence'];
    expect($licence['per'])->toBe('vcpu')->and($licence['prices']['hourly']['amount']['amount'])->toBe('0.40')->and($licence['prices']['annual']['amount']['amount'])->toBe('2500.00')
        ->and(collect($catalog['sizes'])->firstWhere('code', 'starter')['prices']['annual']['amount']['amount'])->toBe('10990.00')
        ->and(collect($catalog['extras'])->firstWhere('code', 'public_ipv4')['prices']['annual']['unit'])->toBe('month');   // no yearly IPv4 price: monthly

    $created = $this->postJson("{$this->base}/virtual-machines", order(['image_id' => $windows->id, 'ssh_key_id' => null, 'size_id' => Size::query()->where('code', 'standard')->value('id')]))
        ->assertCreated()->assertJsonPath('data.licence_name', 'Windows Server licence')->json('data');
    expect($created['initial_password'])->toBeString()->toHaveLength(20);
    $this->travel(9)->seconds();
    $shown = $this->getJson("{$this->base}/virtual-machines/{$created['id']}")->json('data');
    expect($shown)->not->toHaveKey('initial_password')->and(json_encode(Machine::query()->find($created['id'])->toArray()))->not->toContain($created['initial_password']);
    $licence = collect($this->sent)->first(fn (Request $r) => str_ends_with($r->url(), '/resources') && $r['external_resource_type'] === 'license.os');
    expect($licence['offering_reference'])->toBe('cloud.licence.windows_server')->and($licence['quantity'])->toBe('4')   // per vCPU on a 4-vCPU machine
        ->and($licence->data())->not->toHaveKey('billing_cycle');
    $this->postJson("{$this->base}/virtual-machines/estimate", ['size_id' => Size::query()->where('code', 'standard')->value('id'), 'image_id' => $windows->id, 'public_ipv4' => false])
        ->assertJsonPath('data.total.amount', '5548.00');   // 6.00 × 730 + 0.40 × 4 × 730, as CloudBill quotes it
});

it('switches billing between hourly and fixed terms in CloudBill, finishing after an outage with the same events', function (): void {
    $id = $this->postJson("{$this->base}/virtual-machines", order())->assertCreated()->json('data.id');
    $this->travel(9)->seconds();
    $this->getJson("{$this->base}/virtual-machines/{$id}")->assertJsonPath('data.status', 'running');

    $this->postJson("{$this->base}/virtual-machines/{$id}/billing", ['billing_cycle' => 'monthly'])->assertOk()->assertJsonPath('data.billing_cycle', 'monthly')
        ->assertJsonPath('data.price.amount.amount', '999.00');
    $events = collect($this->sent)->filter(fn (Request $r) => str_ends_with($r->url(), '/resource-events'))->values();
    expect($events)->toHaveCount(2)   // the machine and its IPv4 both move from hourly to the monthly term
        ->and($events[0]->data())->not->toHaveKey('changes')->and($events[0]['billing_cycle'])->toBe('monthly')   // same offering, its monthly price
        ->and($events[0]['event_id'])->toBe("billing:compute.instance:{$id}:1")
        ->and($events[1]->data())->not->toHaveKey('changes')->and($events[1]['billing_cycle'])->toBe('monthly');

    // CloudBill fails while recording the next switch: saved, then finished by the sync with the same event and time.
    $this->eventsDown = true;
    $this->postJson("{$this->base}/virtual-machines/{$id}/billing", ['billing_cycle' => 'annual'])->assertStatus(409);
    $this->eventsDown = false;
    expect(Machine::query()->find($id)->pending_billing_change)->not->toBeNull();
    $this->artisan('platform:machines:sync')->assertSuccessful();
    $machine = Machine::query()->find($id);
    expect($machine->billing_cycle)->toBe('annual')->and($machine->pending_billing_change)->toBeNull()->and($machine->billing_version)->toBe(2);
    $last = collect($this->sent)->filter(fn (Request $r) => str_ends_with($r->url(), '/resource-events'))->last();
    expect($last['event_id'])->toBe("billing:compute.instance:{$id}:2")->and($last['billing_cycle'])->toBe('annual')->and($last->data())->not->toHaveKey('changes');

    $this->postJson("{$this->base}/virtual-machines/{$id}/billing", ['billing_cycle' => 'hourly'])->assertOk()->assertJsonPath('data.billing_cycle', 'hourly');
    $back = collect($this->sent)->filter(fn (Request $r) => str_ends_with($r->url(), '/resource-events'))->slice(-2)->values();
    // Same offerings, their hourly prices: CloudBill is told the cycle ("hourly"), not a new offering.
    expect($back[0]['billing_cycle'])->toBe('hourly')->and($back[1]['billing_cycle'])->toBe('hourly')->and($back[0]->data())->not->toHaveKey('changes');
    expect(collect($this->getJson("{$this->base}/virtual-machines/{$id}")->json('data.events'))->where('action', 'billing')->pluck('outcome')->all())->toContain('succeeded');

    // CloudBill completely down: a clear 503, nothing changed.
    $this->cloudBillDown = true;
    $this->postJson("{$this->base}/virtual-machines/{$id}/billing", ['billing_cycle' => 'monthly'])->assertStatus(503)->assertJsonPath('code', 'billing_unavailable');
    expect(Machine::query()->find($id)->pending_billing_change)->toBeNull();
});

/** A running machine in Mumbai, for volumes and addresses to attach to. */
function runningMachine(): string
{
    $id = test()->postJson(test()->base.'/virtual-machines', order(['public_ipv4' => false]))->assertCreated()->json('data.id');
    test()->travel(9)->seconds();
    test()->getJson(test()->base."/virtual-machines/{$id}")->assertJsonPath('data.status', 'running');

    return $id;
}

it('creates a volume, attaches it when it exists, bills it per GB from then on, and deletes it only detached', function (): void {
    $machine = runningMachine();
    $mumbai = Region::query()->where('code', 'in-mum-1')->value('id');
    $this->postJson("{$this->base}/volumes/estimate", ['size_gb' => 100])->assertOk()->assertJsonPath('data.total.amount', '803.00')->assertJsonPath('data.unit_price.amount.amount', '0.01');

    $volume = $this->postJson("{$this->base}/volumes", ['name' => 'data-01', 'region_id' => $mumbai, 'size_gb' => 100, 'virtual_machine_id' => $machine])
        ->assertCreated()->assertJsonPath('data.status', 'creating')->json('data');
    $this->getJson("{$this->base}/volumes?virtual_machine_id={$machine}")->assertJsonCount(1, 'data');   // listed on the machine while on its way
    $this->travel(9)->seconds();
    $this->getJson("{$this->base}/volumes/{$volume['id']}")->assertJsonPath('data.status', 'attaching');   // exists, now attaching as ordered
    $this->travel(9)->seconds();
    $this->getJson("{$this->base}/volumes/{$volume['id']}")->assertJsonPath('data.status', 'attached')->assertJsonPath('data.device', '/dev/vdb')
        ->assertJsonPath('data.virtual_machine.id', $machine)->assertJsonPath('data.price.amount.amount', '1.10');   // 100 GB × 0.011 per hour
    $registered = collect($this->sent)->first(fn (Request $r) => str_ends_with($r->url(), '/resources') && $r['external_resource_type'] === 'storage.volume');
    expect($registered['offering_reference'])->toBe('cloud.storage.class.block_storage_ssd')->and($registered['quantity'])->toBe('100')->and($registered['external_resource_id'])->toBe($volume['id']);
    $this->getJson("{$this->base}/volumes?virtual_machine_id={$machine}")->assertJsonCount(1, 'data');

    $this->deleteJson("{$this->base}/volumes/{$volume['id']}")->assertStatus(409)->assertJsonPath('message', 'Detach the volume first.');
    $this->postJson("{$this->base}/volumes/{$volume['id']}/detach")->assertOk()->assertJsonPath('data.status', 'detaching');
    $this->travel(9)->seconds();
    $this->getJson("{$this->base}/volumes/{$volume['id']}")->assertJsonPath('data.status', 'available')->assertJsonPath('data.virtual_machine', null);
    $this->deleteJson("{$this->base}/volumes/{$volume['id']}")->assertOk()->assertJsonPath('data.status', 'deleting');
    $this->travel(9)->seconds();
    $this->getJson("{$this->base}/volumes/{$volume['id']}")->assertJsonPath('data.status', 'deleted');
    $terminated = collect($this->sent)->first(fn (Request $r) => str_ends_with($r->url(), '/resource-events') && $r['external_resource_type'] === 'storage.volume');
    expect($terminated['type'])->toBe('terminated')->and($terminated['external_resource_id'])->toBe($volume['id']);
});

it('sells volumes by storage class: each priced on its own and offered only in regions with its disk offering', function (): void {
    $mumbai = Region::query()->where('code', 'in-mum-1')->value('id');
    $pune = Region::query()->where('code', 'in-pnq-1')->value('id');
    $hdd = Extra::query()->create(['code' => 'block_storage_hdd', 'kind' => Extra::VOLUME, 'name' => 'HDD', 'quantity_basis' => 'gb', 'sort' => 5, 'is_enabled' => true,
        'cloudbill_offering' => 'cloud.storage.class.block_storage_hdd', 'cloudbill_charge_type' => 'usage', 'cloudbill_meter' => 'storage.volume.hours', 'price_unit' => 'hour']);
    ProductOffering::query()->create(['product_type' => ProductOffering::STORAGE_CLASS, 'product_id' => $hdd->id, 'region_id' => $mumbai, 'offering_id' => 'do-hdd', 'details' => ['name' => 'HDD (custom size)']]);
    $this->rates['cloud.storage.class.block_storage_hdd|'] = '0.004';

    $classes = collect($this->getJson("{$this->base}/catalog")->json('data.storage_classes'));
    expect($classes->pluck('name')->all())->toBe(['SSD block storage', 'HDD'])
        ->and($classes->firstWhere('name', 'HDD')['region_ids'])->toBe([$mumbai]);
    $this->postJson("{$this->base}/volumes/estimate", ['size_gb' => 100, 'region_id' => $mumbai, 'storage_class_id' => $hdd->id])->assertOk()->assertJsonPath('data.total.amount', '292.00');   // 100 × 0.004 × 730

    $this->postJson("{$this->base}/volumes", ['name' => 'cold-1', 'region_id' => $pune, 'size_gb' => 100, 'storage_class_id' => $hdd->id])
        ->assertUnprocessable()->assertJsonValidationErrors(['storage_class_id' => 'not offered in this region']);
    $volume = $this->postJson("{$this->base}/volumes", ['name' => 'cold-1', 'region_id' => $mumbai, 'size_gb' => 100, 'storage_class_id' => $hdd->id])
        ->assertCreated()->assertJsonPath('data.storage_class.name', 'HDD')->json('data.id');
    $this->travel(9)->seconds();
    $this->getJson("{$this->base}/volumes/{$volume}")->assertJsonPath('data.status', 'available');
    expect(collect($this->sent)->first(fn (Request $r) => str_ends_with($r->url(), '/resources') && $r['external_resource_id'] === $volume)['offering_reference'])->toBe('cloud.storage.class.block_storage_hdd');

    // Without a class: the region's first (SSD), as before.
    $this->postJson("{$this->base}/volumes", ['name' => 'fast-1', 'region_id' => $pune, 'size_gb' => 20])->assertCreated()->assertJsonPath('data.storage_class.name', 'SSD block storage');
});

it('sells volume plans (fixed sizes of a class) besides custom sizes, and moves a volume between them, growing only', function (): void {
    $mumbai = Region::query()->where('code', 'in-mum-1')->value('id');
    $ssd = Extra::query()->where('kind', Extra::VOLUME)->orderBy('sort')->firstOrFail();
    $small = VolumePlan::query()->create(['storage_class_id' => $ssd->id, 'name' => 'SSD 50 GB', 'size_gb' => 50]);
    $large = VolumePlan::query()->create(['storage_class_id' => $ssd->id, 'name' => 'SSD 100 GB', 'size_gb' => 100]);
    foreach ([[$small, 'do-ssd-50'], [$large, 'do-ssd-100']] as [$plan, $offering]) {
        ProductOffering::query()->create(['product_type' => ProductOffering::VOLUME_PLAN, 'product_id' => $plan->id, 'region_id' => $mumbai, 'offering_id' => $offering, 'details' => ['name' => $plan->name]]);
    }
    $plans = collect($this->getJson("{$this->base}/catalog")->json('data.storage_classes.0.plans'));
    expect($plans->pluck('size_gb')->all())->toBe([50, 100])->and($plans->first()['region_ids'])->toBe([$mumbai]);
    // Each size as CloudBill prices it (the page never multiplies a per-GB price itself).
    $this->postJson("{$this->base}/volumes/estimate", ['size_gb' => 10, 'region_id' => $mumbai, 'storage_class_id' => $ssd->id])->assertOk()
        ->assertJsonPath("data.plan_prices.{$small->id}.amount.amount", bcmul($this->rates['cloud.storage.class.block_storage_ssd|'], '50', 2))
        ->assertJsonPath("data.plan_prices.{$large->id}.amount.amount", bcmul($this->rates['cloud.storage.class.block_storage_ssd|'], '100', 2));

    $pune = Region::query()->where('code', 'in-pnq-1')->value('id');
    $this->postJson("{$this->base}/volumes", ['name' => 'p-0', 'region_id' => $pune, 'volume_plan_id' => $small->id])->assertUnprocessable()->assertJsonValidationErrors('volume_plan_id');
    $volume = $this->postJson("{$this->base}/volumes", ['name' => 'p-1', 'region_id' => $mumbai, 'volume_plan_id' => $small->id])->assertCreated()
        ->assertJsonPath('data.size_gb', 50)->assertJsonPath('data.plan.name', 'SSD 50 GB')->json('data.id');
    $this->travel(9)->seconds();
    $this->getJson("{$this->base}/volumes/{$volume}")->assertJsonPath('data.status', 'available');
    expect(DB::table('sim_volumes')->where('id', Volume::query()->findOrFail($volume)->provider_volume_id)->value('size_gb'))->toBe(50);

    // To the bigger plan (its offering), then off plans to a custom size (the class's custom offering); never smaller.
    $this->postJson("{$this->base}/volumes/{$volume}/resize", ['volume_plan_id' => $large->id])->assertOk()->assertJsonPath('data.status', 'resizing');
    $this->travel(9)->seconds();
    $this->getJson("{$this->base}/volumes/{$volume}")->assertJsonPath('data.size_gb', 100)->assertJsonPath('data.plan.name', 'SSD 100 GB');
    $this->postJson("{$this->base}/volumes/{$volume}/resize", ['volume_plan_id' => $small->id])->assertUnprocessable()->assertJsonValidationErrors('size_gb');
    $this->postJson("{$this->base}/volumes/{$volume}/resize", ['size_gb' => 150])->assertOk();
    $this->travel(9)->seconds();
    $this->getJson("{$this->base}/volumes/{$volume}")->assertJsonPath('data.size_gb', 150)->assertJsonPath('data.plan', null);
});

it('takes recurring snapshots on a schedule, billed like manual ones, keeping the newest', function (): void {
    $mumbai = Region::query()->where('code', 'in-mum-1')->value('id');
    $volume = $this->postJson("{$this->base}/volumes", ['name' => 'db-data', 'region_id' => $mumbai, 'size_gb' => 40])->assertCreated()->json('data.id');
    $this->travel(9)->seconds();
    $this->getJson("{$this->base}/volumes/{$volume}")->assertJsonPath('data.status', 'available');

    $this->postJson("{$this->base}/volumes/{$volume}/snapshot-schedules", ['interval' => 'weekly', 'minute' => 0, 'hour' => 2, 'timezone' => 'Asia/Kolkata', 'keep' => 2])
        ->assertUnprocessable()->assertJsonValidationErrors('day');
    $schedule = $this->postJson("{$this->base}/volumes/{$volume}/snapshot-schedules", ['interval' => 'hourly', 'minute' => 15, 'timezone' => 'Asia/Calcutta', 'keep' => 2])   // an older name browsers still give
        ->assertCreated()->assertJsonPath('data.interval', 'hourly')->json('data.id');
    $this->postJson("{$this->base}/volumes/{$volume}/snapshot-schedules", ['interval' => 'hourly', 'minute' => 30, 'timezone' => 'Asia/Kolkata', 'keep' => 2])
        ->assertUnprocessable()->assertJsonValidationErrors(['interval' => 'taking snapshots hourly']);
    expect(DB::table('snapshot_schedules')->where('id', $schedule)->value('provider_policy_id'))->not->toBeNull();

    // Three hours on: CloudStack took three and kept the newest two; the oldest ends here and its billing stops.
    foreach (range(1, 3) as $hour) {   // the sync runs every minute: each hour's snapshot is seen
        $this->travel(1)->hours();
        $this->artisan('platform:volumes:sync')->assertSuccessful();
    }
    $this->getJson("{$this->base}/volumes/{$volume}/snapshot-schedules")->assertJsonPath('data.0.snapshots', 2);
    $taken = DB::table('snapshots')->where('schedule_id', $schedule)->orderBy('ready_at')->get();
    expect($taken)->toHaveCount(3)->and($taken[0]->status)->toBe('deleted')->and($taken[1]->status)->toBe('ready');
    $registered = collect($this->sent)->filter(fn (Request $r) => str_ends_with($r->url(), '/resources') && $r['external_resource_type'] === 'storage.snapshot');
    expect($registered)->toHaveCount(3)->and($registered->first()['offering_reference'])->toBe('cloud.storage.snapshot');
    expect(collect($this->sent)->contains(fn (Request $r) => str_ends_with($r->url(), '/resource-events') && $r['external_resource_id'] === $taken[0]->id && $r['type'] === 'terminated'))->toBeTrue();

    $this->deleteJson("{$this->base}/snapshot-schedules/{$schedule}")->assertNoContent();
    $this->getJson("{$this->base}/volumes/{$volume}/snapshot-schedules")->assertJsonCount(0, 'data');
    expect(DB::table('sim_snapshot_policies')->count())->toBe(0);
});

it('registers an organization\'s own templates and ISOs, from a URL or by upload, bills their storage and makes machines from them', function (): void {
    $mumbai = Region::query()->where('code', 'in-mum-1')->value('id');
    Extra::query()->where('code', 'image_storage')->update(['cloudbill_offering' => 'cloud.storage.image', 'cloudbill_charge_type' => 'usage', 'cloudbill_meter' => 'storage.image.hours',
        'price_unit' => 'hour', 'is_enabled' => true]);
    $this->rates['cloud.storage.image|'] = '0.003';
    $this->getJson("{$this->base}/os-types?region_id={$mumbai}")->assertOk()->assertJsonPath('data.0.name', 'Ubuntu 24.04 LTS');
    // Their storage price, shown before one is added: CloudBill's per-GB rate for the account.
    $this->getJson("{$this->base}/images")->assertJsonPath('meta.billed', true)->assertJsonPath('meta.per_gb.unit', 'hour')->assertJsonPath('meta.per_gb.monthly.amount', '2.19');   // 0.003 × 730 hours

    $this->postJson("{$this->base}/images", ['kind' => 'template', 'region_id' => $mumbai, 'name' => 'golden', 'os_type_id' => 'os-ubuntu', 'url' => 'https://images.example.com/g.qcow2'])
        ->assertUnprocessable()->assertJsonValidationErrors('format');
    $template = $this->postJson("{$this->base}/images", ['kind' => 'template', 'region_id' => $mumbai, 'name' => 'golden', 'description' => 'Our base', 'os_type_id' => 'os-ubuntu',
        'format' => 'QCOW2', 'url' => 'https://images.example.com/g.qcow2', 'ssh_key_enabled' => true, 'default_username' => 'ubuntu'])
        ->assertCreated()->assertJsonPath('data.status', 'registering')->assertJsonPath('data.upload', null)->json('data.id');
    // Upload: the browser gets where to send the file; it waits for it.
    $upload = $this->postJson("{$this->base}/images", ['kind' => 'iso', 'region_id' => $mumbai, 'name' => 'installer', 'os_type_id' => 'os-debian'])->assertCreated()->json('data');
    expect($upload['upload']['url'])->toStartWith('https://')->and($upload['upload']['signature'])->not->toBeEmpty();

    // Not in the public catalog; ready once the cloud has the file, then billed per GB.
    expect(collect($this->getJson("{$this->base}/catalog")->json('data.images'))->pluck('name'))->not->toContain('golden');
    $this->travel(SimulatedCloudStack::IMAGE_READY_SECONDS + 1)->seconds();
    $this->getJson("{$this->base}/images?kind=iso")->assertJsonPath('data.0.status', 'ready');
    $this->getJson("{$this->base}/images?kind=template")->assertJsonCount(1, 'data')->assertJsonPath('data.0.status', 'ready')->assertJsonPath('data.0.size_gb', 3)->assertJsonPath('data.0.billed', true);
    Http::assertSent(fn (Request $r): bool => str_ends_with($r->url(), '/resources') && $r['external_resource_type'] === 'storage.image' && $r['external_resource_id'] === $template && $r['quantity'] === '3');
    // Its icon: the portal OS the OS type names (Ubuntu 24.04 LTS → Ubuntu), or one chosen.
    expect(Image::query()->findOrFail($template)->operating_system_id)->toBe(OperatingSystem::query()->where('name', 'Ubuntu')->value('id'));
    $this->patchJson("{$this->base}/images/{$template}", ['name' => 'golden-v2', 'os_type_id' => 'os-debian'])->assertOk()->assertJsonPath('data.os_name', 'Debian')->assertJsonPath('data.os_type_id', 'os-debian')
        ->assertJsonPath('data.operating_system_id', OperatingSystem::query()->where('name', 'Debian')->value('id'));
    expect(DB::table('sim_images')->where('id', DB::table('product_offerings')->where('product_id', $template)->value('offering_id'))->value('name'))->toBe('golden-v2');

    // A machine from the template; another organization can't use it.
    $machine = $this->postJson("{$this->base}/virtual-machines", order(['name' => 'from-golden', 'image_id' => $template]))->assertCreated()->json('data.id');
    $this->travel(9)->seconds();
    $this->getJson("{$this->base}/virtual-machines/{$machine}")->assertJsonPath('data.status', 'running');

    // A machine from the ISO: onto an empty boot disk (a size without a disk of its own).
    Size::query()->where('code', 'c2-4')->update(['cloudbill_offering' => 'cloud.compute.plan.c2-4', 'cloudbill_charge_type' => 'usage', 'cloudbill_meter' => 'compute.instance.hours', 'price_unit' => 'hour', 'is_enabled' => true]);
    $this->rates['cloud.compute.plan.c2-4|'] = '2.56';
    $this->postJson("{$this->base}/virtual-machines", order(['name' => 'from-iso', 'image_id' => $upload['id']]))->assertUnprocessable()->assertJsonValidationErrors('size_id');
    $fromIso = $this->postJson("{$this->base}/virtual-machines", order(['name' => 'from-iso', 'image_id' => $upload['id'], 'size_id' => Size::query()->where('code', 'c2-4')->value('id'), 'boot_disk_gb' => 30, 'ssh_key_id' => null]))
        ->assertCreated()->json('data.id');
    $this->travel(9)->seconds();
    $this->getJson("{$this->base}/virtual-machines/{$fromIso}")->assertJsonPath('data.status', 'running');

    // Deleted: its charges stop; machines made from it keep running.
    $this->deleteJson("{$this->base}/images/{$template}")->assertNoContent();
    $this->getJson("{$this->base}/images?kind=template")->assertJsonCount(0, 'data');
    Http::assertSent(fn (Request $r): bool => str_ends_with($r->url(), '/resource-events') && $r['external_resource_id'] === $template && $r['type'] === 'terminated');
    expect(Machine::query()->findOrFail($machine)->status->value)->toBe('running')
        ->and(Image::query()->public()->where('name', 'golden-v2')->exists())->toBeFalse();
});

it('makes templates of a boot disk, from its snapshot or the stopped machine\'s disk, and machines from them', function (): void {
    Size::query()->where('code', 'c2-4')->update(['cloudbill_offering' => 'cloud.compute.plan.c2-4', 'cloudbill_charge_type' => 'usage', 'cloudbill_meter' => 'compute.instance.hours', 'price_unit' => 'hour', 'is_enabled' => true]);
    $this->rates['cloud.compute.plan.c2-4|'] = '2.56';
    $basic = Size::query()->where('code', 'c2-4')->value('id');
    $machine = $this->postJson("{$this->base}/virtual-machines", order(['size_id' => $basic, 'boot_disk_gb' => 30, 'volumes' => [20]]))->assertCreated()->json('data.id');
    $this->travel(9)->seconds();
    $this->getJson("{$this->base}/virtual-machines/{$machine}")->assertJsonPath('data.status', 'running');
    $this->travel(9)->seconds();
    $this->getJson("{$this->base}/volumes?virtual_machine_id={$machine}");
    $boot = Volume::query()->where('machine_id', $machine)->where('kind', 'boot')->sole();
    $this->travel(9)->seconds();   // its data disk is made, then attached
    $data = Volume::query()->where('kind', 'data')->where('name', 'web-prod-01-data-1')->sole();
    $this->getJson("{$this->base}/volumes/{$data->id}");
    $form = ['name' => 'web-golden', 'os_type_id' => 'os-ubuntu', 'ssh_key_enabled' => true];

    // From a snapshot of the boot disk (a data disk's doesn't boot).
    $bootSnap = $this->postJson("{$this->base}/snapshots", ['volume_id' => $boot->id, 'name' => 'boot-1'])->assertCreated()->json('data.id');
    $dataSnap = $this->postJson("{$this->base}/snapshots", ['volume_id' => $data->id, 'name' => 'data-1'])->assertCreated()->json('data.id');
    $this->travel(9)->seconds();
    $this->getJson("{$this->base}/snapshots?kind=volume");
    $this->postJson("{$this->base}/snapshots/{$dataSnap}/template", $form)->assertConflict();
    // The cloud's storage failing: it shows as failed, with why, not "registering" for ever.
    app(SimulatedCloudStack::class)->failNext('create_template', 'No remote endpoint to send command, check if host or ssvm is down?');
    $broken = $this->postJson("{$this->base}/snapshots/{$bootSnap}/template", [...$form, 'name' => 'broken'])->assertCreated()->json('data.id');
    $this->travel(9)->seconds();
    $this->getJson("{$this->base}/images?kind=template")->assertJsonPath('data.0.status', 'failed')->assertJsonPath('data.0.failure_message', fn (string $m) => str_contains($m, 'could not make it'));
    $this->deleteJson("{$this->base}/images/{$broken}")->assertNoContent();
    $fromSnap = $this->postJson("{$this->base}/snapshots/{$bootSnap}/template", $form)->assertCreated()->assertJsonPath('data.status', 'registering')->json('data.id');

    // From the boot disk itself, once the machine is stopped.
    $this->postJson("{$this->base}/volumes/{$boot->id}/template", [...$form, 'name' => 'web-golden-2'])->assertConflict();
    $this->postJson("{$this->base}/virtual-machines/{$machine}/stop")->assertOk();
    $this->travel(9)->seconds();
    $this->getJson("{$this->base}/virtual-machines/{$machine}")->assertJsonPath('data.status', 'stopped');
    $this->postJson("{$this->base}/volumes/{$boot->id}/template", [...$form, 'name' => 'web-golden'])->assertUnprocessable()->assertJsonValidationErrors('name');   // taken
    $this->postJson("{$this->base}/volumes/{$boot->id}/template", [...$form, 'name' => 'web-golden-2'])->assertCreated();

    // Ready like any template of theirs, then a machine from it.
    $this->travel(SimulatedCloudStack::IMAGE_READY_SECONDS + 1)->seconds();
    $mine = $this->getJson("{$this->base}/images?kind=template")->assertJsonCount(2, 'data')->json('data');
    expect(collect($mine)->pluck('status')->unique()->all())->toBe(['ready'])->and(collect($mine)->pluck('source')->sort()->values()->all())->toBe(['snapshot', 'volume']);
    $made = $this->postJson("{$this->base}/virtual-machines", order(['name' => 'from-golden', 'image_id' => $fromSnap, 'size_id' => $basic, 'boot_disk_gb' => 30]))->assertCreated()->json('data.id');
    $this->travel(9)->seconds();
    $this->getJson("{$this->base}/virtual-machines/{$made}")->assertJsonPath('data.status', 'running');
});

it('keeps to the volume storage limit and refuses a machine in another region', function (): void {
    limits(['storage.disk_gb' => 150]);
    $mumbai = Region::query()->where('code', 'in-mum-1')->value('id');
    $pune = Region::query()->where('code', 'in-pnq-1')->value('id');
    $machine = runningMachine();
    $this->postJson("{$this->base}/volumes", ['name' => 'a', 'region_id' => $mumbai, 'size_gb' => 100])->assertCreated();
    $this->postJson("{$this->base}/volumes", ['name' => 'b', 'region_id' => $mumbai, 'size_gb' => 60])->assertUnprocessable()->assertJsonValidationErrors(['size_gb' => "160 of your organization's 150 GB"]);
    $this->postJson("{$this->base}/volumes", ['name' => 'c', 'region_id' => $pune, 'size_gb' => 20, 'virtual_machine_id' => $machine])->assertUnprocessable()->assertJsonValidationErrors('virtual_machine_id');
    $this->postJson("{$this->base}/volumes", ['name' => 'd', 'region_id' => $mumbai, 'size_gb' => 5])->assertUnprocessable()->assertJsonValidationErrors('size_gb');
    $this->getJson("{$this->base}/volumes")->assertJsonPath('limits.volume_gb', 100)->assertJsonPath('limits.max_volume_gb', 150);
});

it('makes a machine\'s things in its account and won\'t attach across accounts', function (): void {
    $machine = runningMachine();
    $account = DB::table('cloud_accounts')->value('provider_account');
    expect(DB::table('machines')->where('id', $machine)->value('provider_account'))->toBe($account);
    $mumbai = Region::query()->where('code', 'in-mum-1')->value('id');
    $volume = $this->postJson("{$this->base}/volumes", ['name' => 'old', 'region_id' => $mumbai, 'size_gb' => 20])->assertCreated()->json('data.id');
    $this->travel(9)->seconds();
    $this->getJson("{$this->base}/volumes/{$volume}")->assertJsonPath('data.status', 'available');
    expect(DB::table('volumes')->where('id', $volume)->value('provider_account'))->toBe($account);
    DB::table('volumes')->where('id', $volume)->update(['provider_account' => null]);   // as if made in the connection's account
    $this->postJson("{$this->base}/volumes/{$volume}/attach", ['virtual_machine_id' => $machine])->assertUnprocessable()->assertJsonValidationErrors(['virtual_machine_id' => 'different cloud accounts']);
});

it('snapshots a running machine with its memory, billed with it, and brings it back running on revert', function (): void {
    Extra::query()->where('code', 'volume_snapshot')->update(['is_enabled' => true]);
    $machine = runningMachine();
    $snap = $this->postJson("{$this->base}/snapshots", ['virtual_machine_id' => $machine, 'name' => 'with-ram', 'snapshot_memory' => true])->assertCreated()
        ->assertJsonPath('data.with_memory', true)->json('data');
    $memoryGb = (int) ceil(Machine::query()->with('size')->findOrFail($machine)->size->memory_mb / 1024);
    $diskOnly = (int) max(DB::table('volumes')->where('machine_id', $machine)->sum('size_gb'), (int) Machine::query()->findOrFail($machine)->boot_disk_gb);
    expect($snap['size_gb'])->toBe($diskOnly + $memoryGb);
    $this->travel(9)->seconds();
    $this->getJson("{$this->base}/snapshots?kind=machine")->assertOk();
    $this->postJson("{$this->base}/virtual-machines/{$machine}/stop")->assertOk();
    $this->travel(9)->seconds();
    $this->getJson("{$this->base}/virtual-machines/{$machine}")->assertJsonPath('data.status', 'stopped');
    $this->postJson("{$this->base}/snapshots", ['virtual_machine_id' => $machine, 'name' => 'no-ram', 'snapshot_memory' => true])->assertUnprocessable()->assertJsonValidationErrors(['snapshot_memory' => 'only while the machine runs']);
    $this->postJson("{$this->base}/snapshots/{$snap['id']}/revert")->assertOk();
    $this->travel(9)->seconds();
    $this->getJson("{$this->base}/snapshots?kind=machine")->assertOk();
    $this->getJson("{$this->base}/virtual-machines/{$machine}")->assertJsonPath('data.status', 'running');
});

it('renames a machine: its display name any time, its hostname only while stopped and unique in the project', function (): void {
    $machine = runningMachine();
    $this->patchJson("{$this->base}/virtual-machines/{$machine}", ['display_name' => 'Web server (prod)'])->assertOk()->assertJsonPath('data.display_name', 'Web server (prod)');
    $this->patchJson("{$this->base}/virtual-machines/{$machine}", ['name' => 'web-2'])->assertUnprocessable()->assertJsonValidationErrors(['name' => 'Stop the machine']);
    $this->postJson("{$this->base}/virtual-machines/{$machine}/stop")->assertOk();
    $this->travel(9)->seconds();
    $this->getJson("{$this->base}/virtual-machines/{$machine}")->assertJsonPath('data.status', 'stopped');
    $this->patchJson("{$this->base}/virtual-machines/{$machine}", ['name' => 'Web_2'])->assertUnprocessable()->assertJsonValidationErrors(['name' => 'lower-case']);
    $this->patchJson("{$this->base}/virtual-machines/{$machine}", ['name' => 'web-2'])->assertOk()->assertJsonPath('data.name', 'web-2');
    expect(DB::table('sim_virtual_machines')->where('id', Machine::query()->findOrFail($machine)->provider_vm_id)->value('name'))->toBe('web-2')
        ->and(DB::table('machine_events')->where('machine_id', $machine)->where('action', 'rename')->count())->toBe(2);
    $this->patchJson("{$this->base}/virtual-machines/{$machine}", ['display_name' => null])->assertOk()->assertJsonPath('data.display_name', null);
});

it('shows and changes only the machine settings staff allow, while stopped, keeping the others', function (): void {
    $machine = runningMachine();
    $this->getJson("{$this->base}/virtual-machines/{$machine}/settings")->assertOk()->assertJsonCount(0, 'data');   // none allowed yet
    DB::table('connections')->update(['settings' => json_encode(['vm_settings' => ['rootDiskController', 'nicAdapter']])]);
    $vm = Machine::query()->findOrFail($machine)->provider_vm_id;
    DB::table('sim_virtual_machines')->where('id', $vm)->update(['details' => json_encode(['hypervisortoolsversion' => 'xenserver61'])]);   // one staff set
    $this->getJson("{$this->base}/virtual-machines/{$machine}/settings")->assertJsonCount(2, 'data')->assertJsonPath('data.1.key', 'rootDiskController')
        ->assertJsonPath('data.1.value', null)->assertJsonPath('data.1.options', ['osdefault', 'ide', 'scsi', 'virtio']);
    $this->putJson("{$this->base}/virtual-machines/{$machine}/settings", ['settings' => ['rootDiskController' => 'virtio']])->assertConflict();   // running
    $this->postJson("{$this->base}/virtual-machines/{$machine}/stop")->assertOk();
    $this->travel(9)->seconds();
    $this->getJson("{$this->base}/virtual-machines/{$machine}")->assertJsonPath('data.status', 'stopped');
    $this->putJson("{$this->base}/virtual-machines/{$machine}/settings", ['settings' => ['keyboard' => 'us']])->assertUnprocessable()->assertJsonValidationErrors(['settings' => 'keyboard']);
    $this->putJson("{$this->base}/virtual-machines/{$machine}/settings", ['settings' => ['rootDiskController' => 'virtio']])->assertOk()->assertJsonPath('data.1.value', 'virtio');
    expect(json_decode((string) DB::table('sim_virtual_machines')->where('id', $vm)->value('details'), true))->toEqual(['hypervisortoolsversion' => 'xenserver61', 'rootDiskController' => 'virtio']);
});

it('keeps machine schedules in the cloud, follows what they do, and holds start schedules while the account can\'t start anything', function (): void {
    $machine = runningMachine();
    $vm = Machine::query()->findOrFail($machine)->provider_vm_id;
    $this->postJson("{$this->base}/virtual-machines/{$machine}/schedules", ['action' => 'stop', 'cron' => 'every day', 'timezone' => 'Asia/Kolkata'])->assertUnprocessable()->assertJsonValidationErrors('cron');
    $this->travelTo(CarbonImmutable::parse('2026-12-07 10:00:00', 'UTC'));   // a Monday, 15:30 in Kolkata
    $stop = $this->postJson("{$this->base}/virtual-machines/{$machine}/schedules", ['action' => 'stop', 'cron' => '0 20 * * 1-5', 'timezone' => 'Asia/Calcutta', 'description' => 'Evenings off'])
        ->assertCreated()->assertJsonPath('data.next_run_at', '2026-12-07T14:30:00Z')->json('data.id');   // 20:00 IST = 14:30 UTC, shown
    $start = $this->postJson("{$this->base}/virtual-machines/{$machine}/schedules", ['action' => 'start', 'cron' => '0 8 * * 1-5', 'timezone' => 'Asia/Kolkata',
        'starts_at' => '2026-12-09T00:00:00Z', 'ends_at' => '2026-12-31T00:00:00Z'])->assertCreated()->assertJsonPath('data.next_run_at', '2026-12-09T02:30:00Z')->json('data.id');
    $cloud = DB::table('sim_vm_schedules')->where('virtual_machine_id', $vm)->orderBy('action')->get();
    expect($cloud->pluck('action')->all())->toBe(['START', 'STOP'])
        ->and($cloud[0]->start_date)->toBe('2026-12-09 05:30:00')->and($cloud[0]->end_date)->toBe('2026-12-31 05:30:00')   // in its zone
        ->and($cloud[1]->schedule)->toBe('0 20 * * 1-5')->and($cloud[1]->timezone)->toBe('Asia/Calcutta')->and((bool) $cloud[1]->enabled)->toBeTrue();

    // Turned off, or its action changed (another schedule in CloudStack).
    $this->putJson("{$this->base}/virtual-machines/{$machine}/schedules/{$stop}", ['action' => 'stop', 'cron' => '0 20 * * 1-5', 'timezone' => 'Asia/Kolkata', 'enabled' => false])->assertOk()->assertJsonPath('data.next_run_at', null);
    expect((bool) DB::table('sim_vm_schedules')->where('action', 'STOP')->value('enabled'))->toBeFalse();
    $this->putJson("{$this->base}/virtual-machines/{$machine}/schedules/{$stop}", ['action' => 'reboot', 'cron' => '0 3 * * *', 'timezone' => 'Asia/Kolkata'])->assertOk();
    expect(DB::table('sim_vm_schedules')->where('virtual_machine_id', $vm)->orderBy('action')->pluck('action')->all())->toBe(['REBOOT', 'START']);

    // The cloud stopped it (a schedule): the portal follows, in its activity.
    DB::table('sim_virtual_machines')->where('id', $vm)->update(['state' => 'Stopped']);
    $this->artisan('platform:machines:sync')->assertSuccessful();
    $this->getJson("{$this->base}/virtual-machines/{$machine}")->assertJsonPath('data.status', 'stopped');
    expect(DB::table('machine_events')->where('machine_id', $machine)->where('action', 'stop')->where('message', 'By a schedule, or outside the portal')->exists())->toBeTrue();

    // A restricted account starts nothing: its start schedule is held off in the cloud, and let go once lifted.
    DB::table('billing_profiles')->update(['restricted_at' => now()]);
    $this->artisan('platform:machines:sync')->assertSuccessful();
    expect((bool) DB::table('sim_vm_schedules')->where('action', 'START')->value('enabled'))->toBeFalse();
    $this->getJson("{$this->base}/virtual-machines/{$machine}/schedules")->assertJsonPath('data.1.held', true);
    DB::table('billing_profiles')->update(['restricted_at' => null]);
    $this->artisan('platform:machines:sync')->assertSuccessful();
    expect((bool) DB::table('sim_vm_schedules')->where('action', 'START')->value('enabled'))->toBeTrue();

    $this->deleteJson("{$this->base}/virtual-machines/{$machine}/schedules/{$start}")->assertNoContent();
    expect(DB::table('sim_vm_schedules')->where('action', 'START')->exists())->toBeFalse();
});

it('keeps machines apart with an affinity group: created, set on a stopped machine, deleted once empty', function (): void {
    $machine = runningMachine();
    $mumbai = Region::query()->where('code', 'in-mum-1')->value('id');
    $this->postJson("{$this->base}/affinity-groups", ['region_id' => $mumbai, 'name' => 'web', 'type' => 'stack'])->assertUnprocessable()->assertJsonValidationErrors('type');
    $group = $this->postJson("{$this->base}/affinity-groups", ['region_id' => $mumbai, 'name' => 'web', 'type' => 'host anti-affinity'])->assertCreated()
        ->assertJsonPath('data.status', 'creating')->assertJsonPath('data.type_label', 'Keep apart: never on the same host')->json('data.id');
    $this->travel(9)->seconds();
    $this->getJson("{$this->base}/affinity-groups")->assertJsonPath('data.0.status', 'ready')->assertJsonPath('meta.types.host affinity', 'Keep together: always on the same host');

    $this->putJson("{$this->base}/virtual-machines/{$machine}/affinity-groups", ['affinity_group_ids' => [$group]])->assertConflict();   // running
    $this->postJson("{$this->base}/virtual-machines/{$machine}/stop")->assertOk();
    $this->travel(9)->seconds();
    $this->getJson("{$this->base}/virtual-machines/{$machine}")->assertJsonPath('data.status', 'stopped');
    $this->putJson("{$this->base}/virtual-machines/{$machine}/affinity-groups", ['affinity_group_ids' => [$group]])->assertOk()->assertJsonPath('data.busy', true);
    $this->travel(9)->seconds();
    $this->getJson("{$this->base}/virtual-machines/{$machine}")->assertJsonPath('data.busy', false)->assertJsonPath('data.affinity_groups.0.name', 'web');
    expect(DB::table('sim_vm_affinity_groups')->count())->toBe(1);
    $this->getJson("{$this->base}/affinity-groups")->assertJsonPath('data.0.machines', 1);
    $this->deleteJson("{$this->base}/affinity-groups/{$group}")->assertConflict();   // a machine is in it

    $this->putJson("{$this->base}/virtual-machines/{$machine}/affinity-groups", ['affinity_group_ids' => []])->assertOk();
    $this->travel(9)->seconds();
    $this->getJson("{$this->base}/virtual-machines/{$machine}")->assertJsonPath('data.affinity_groups', []);
    $this->deleteJson("{$this->base}/affinity-groups/{$group}")->assertOk()->assertJsonPath('data.status', 'deleting');
    $this->travel(9)->seconds();
    $this->getJson("{$this->base}/affinity-groups")->assertJsonCount(0, 'data');
});

it('adds a network to a machine, makes it the default, and removes the old one (not while it is the default)', function (): void {
    $machine = runningMachine();
    $first = Machine::query()->findOrFail($machine)->network_id;
    $mumbai = Region::query()->where('code', 'in-mum-1')->value('id');
    $second = $this->postJson("{$this->base}/networks", ['name' => 'backend', 'region_id' => $mumbai, 'offering_id' => standardOffering(), 'cidr' => '10.50.0.0/24'])->assertCreated()->json('data.id');
    $this->getJson("{$this->base}/virtual-machines/{$machine}/nics")->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.is_default', true)->assertJsonPath('data.0.network.id', $first);

    $this->postJson("{$this->base}/virtual-machines/{$machine}/nics", ['network_id' => $second])->assertOk()->assertJsonPath('data.busy', true);
    $this->travel(9)->seconds();
    $this->getJson("{$this->base}/virtual-machines/{$machine}")->assertJsonPath('data.busy', false)->assertJsonPath('data.status', 'running');
    $nics = $this->getJson("{$this->base}/virtual-machines/{$machine}/nics")->assertJsonCount(2, 'data')->json('data');
    $this->postJson("{$this->base}/virtual-machines/{$machine}/nics", ['network_id' => $second])->assertUnprocessable()->assertJsonValidationErrors(['network_id' => 'already on']);
    $this->deleteJson("{$this->base}/virtual-machines/{$machine}/nics/{$nics[0]['id']}")->assertConflict();   // the default

    $this->postJson("{$this->base}/virtual-machines/{$machine}/nics/{$nics[1]['id']}/default")->assertOk();
    $this->travel(9)->seconds();
    $this->getJson("{$this->base}/virtual-machines/{$machine}")->assertJsonPath('data.busy', false);
    expect(Machine::query()->findOrFail($machine)->network_id)->toBe($second);
    $this->getJson("{$this->base}/virtual-machines/{$machine}/nics")->assertJsonPath('data.0.network.id', $second)->assertJsonPath('data.0.is_default', true);

    $this->deleteJson("{$this->base}/virtual-machines/{$machine}/nics/{$nics[0]['id']}")->assertOk();
    $this->travel(9)->seconds();
    $this->getJson("{$this->base}/virtual-machines/{$machine}")->assertJsonPath('data.busy', false);
    $this->getJson("{$this->base}/virtual-machines/{$machine}/nics")->assertJsonCount(1, 'data');
});

it('reinstalls a machine from another image, and its licence billing follows: Linux to Windows and back', function (): void {
    $machine = runningMachine();
    $region = Machine::query()->findOrFail($machine)->region_id;
    $windows = Image::query()->offered()->where('os_family', 'windows')->get()->first(fn (Image $i) => $i->offeringIn($region) !== null)?->id;
    $ubuntu = Image::query()->offered()->where('name', 'Ubuntu 24.04 LTS')->get()->first(fn (Image $i) => $i->offeringIn($region) !== null)?->id;
    $this->postJson("{$this->base}/virtual-machines/{$machine}/reinstall", ['image_id' => $windows])->assertOk()->assertJsonPath('data.busy', true);
    $this->travel(9)->seconds();
    $this->getJson("{$this->base}/virtual-machines/{$machine}")->assertJsonPath('data.status', 'running')->assertJsonPath('data.busy', false)->assertJsonPath('data.image.os_family', 'windows');
    $licence = collect($this->sent)->last(fn (Request $r) => str_ends_with($r->url(), '/resources') && $r['external_resource_type'] === 'license.os');
    expect($licence['external_resource_id'])->toBe($machine)->and(Machine::query()->findOrFail($machine)->licence_price_reference)->not->toBeNull()
        ->and(DB::table('sim_virtual_machines')->where('id', Machine::query()->findOrFail($machine)->provider_vm_id)->value('template_id'))->toBe(Image::query()->findOrFail($windows)->offeringIn(Machine::query()->findOrFail($machine)->region_id)?->offering_id);

    $this->postJson("{$this->base}/virtual-machines/{$machine}/reinstall", ['image_id' => $ubuntu])->assertOk();
    $this->travel(9)->seconds();
    $this->getJson("{$this->base}/virtual-machines/{$machine}")->assertJsonPath('data.image.os_family', 'linux');
    expect(collect($this->sent)->filter(fn (Request $r) => str_ends_with($r->url(), '/resource-events') && $r['type'] === 'terminated' && $r['external_resource_type'] === 'license.os'))->toHaveCount(1)
        ->and(Machine::query()->findOrFail($machine)->licence_price_reference)->toBeNull();

    // On a monthly term the licence can't change here: hourly first.
    Machine::query()->whereKey($machine)->update(['billing_cycle' => 'monthly']);
    $this->postJson("{$this->base}/virtual-machines/{$machine}/reinstall", ['image_id' => $windows])->assertUnprocessable()->assertJsonValidationErrors(['image_id' => 'hourly billing first']);
});

it('puts another SSH key on a stopped machine, which becomes its key once the cloud is done', function (): void {
    $machine = runningMachine();
    $office = $this->postJson("{$this->base}/ssh-keys", ['name' => 'office', 'public_key' => 'ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIBV0YfHnuQZzI2bXy4VSDT0e4CyM+38n0b1V3XvLyX8M staging'])->assertCreated()->json('data.id');
    $this->postJson("{$this->base}/virtual-machines/{$machine}/ssh-key", ['ssh_key_id' => $office])->assertConflict();   // running
    $this->postJson("{$this->base}/virtual-machines/{$machine}/stop")->assertOk();
    $this->travel(9)->seconds();
    $this->getJson("{$this->base}/virtual-machines/{$machine}")->assertJsonPath('data.status', 'stopped');
    $this->postJson("{$this->base}/virtual-machines/{$machine}/ssh-key", ['ssh_key_id' => $office])->assertOk()->assertJsonPath('data.busy', true);
    expect(Machine::query()->findOrFail($machine)->ssh_key_name)->toBe('laptop');   // not yet
    $this->travel(9)->seconds();
    $this->getJson("{$this->base}/virtual-machines/{$machine}")->assertJsonPath('data.status', 'stopped');
    expect(Machine::query()->findOrFail($machine)->ssh_key_name)->toBe('office')
        ->and(DB::table('sim_virtual_machines')->where('id', Machine::query()->findOrFail($machine)->provider_vm_id)->value('ssh_public_key'))->toBe(DB::table('ssh_keys')->where('id', $office)->value('public_key'));
});

it('opens a running machine\'s console by a short-lived URL, and records it', function (): void {
    $machine = runningMachine();
    $url = $this->postJson("{$this->base}/virtual-machines/{$machine}/console")->assertOk()->assertJsonPath('data.object', 'machine_console')->json('data.url');
    expect($url)->toStartWith('https://')->and($this->postJson("{$this->base}/virtual-machines/{$machine}/console")->json('data.url'))->not->toBe($url)   // a new one each time
        ->and(DB::table('machine_events')->where('machine_id', $machine)->where('action', 'console')->count())->toBe(2);
    $this->postJson("{$this->base}/virtual-machines/{$machine}/stop")->assertOk();
    $this->travel(9)->seconds();
    $this->getJson("{$this->base}/virtual-machines/{$machine}")->assertJsonPath('data.status', 'stopped');
    $this->postJson("{$this->base}/virtual-machines/{$machine}/console")->assertConflict();
});

it('keeps a destroyed machine\'s volumes, detached and still billed', function (): void {
    $machine = runningMachine();
    $mumbai = Region::query()->where('code', 'in-mum-1')->value('id');
    $volume = $this->postJson("{$this->base}/volumes", ['name' => 'keep', 'region_id' => $mumbai, 'size_gb' => 20, 'virtual_machine_id' => $machine])->json('data.id');
    $this->travel(9)->seconds();
    $this->getJson("{$this->base}/volumes/{$volume}");
    $this->travel(9)->seconds();
    $this->getJson("{$this->base}/volumes/{$volume}")->assertJsonPath('data.status', 'attached');

    $this->deleteJson("{$this->base}/virtual-machines/{$machine}", ['confirm_name' => 'web-prod-01'])->assertOk();
    $this->travel(9)->seconds();
    $this->getJson("{$this->base}/virtual-machines/{$machine}")->assertJsonPath('data.status', 'destroyed');
    $this->getJson("{$this->base}/volumes/{$volume}")->assertJsonPath('data.status', 'available')->assertJsonPath('data.virtual_machine', null);
    expect(collect($this->sent)->contains(fn (Request $r) => str_ends_with($r->url(), '/resource-events') && $r['external_resource_id'] === $volume))->toBeFalse();
});

/** The Standard network offering's id (configured in beforeEach). */
function standardOffering(): string
{
    return NetworkOffering::query()->where('code', 'isolated-standard')->value('id');
}

it('gives a machine its public IPv4 by static NAT with the sign-in port open, lets customers add and delete firewall rules, and releases it with the machine', function (): void {
    $id = $this->postJson("{$this->base}/virtual-machines", order())->assertCreated()->json('data.id');
    $this->travel(9)->seconds();
    $this->getJson("{$this->base}/virtual-machines/{$id}")->assertJsonPath('data.status', 'running')->assertJsonPath('data.public_ip', null);
    $this->travel(9)->seconds();
    $machine = $this->getJson("{$this->base}/virtual-machines/{$id}")->json('data');
    $ipId = $machine['public_ip_id'];
    $vm = Machine::query()->findOrFail($id);
    expect($machine['public_ip'])->toBe(DB::table('sim_virtual_machines')->where('id', $vm->provider_vm_id)->value('public_ip'))->not->toBeNull();

    // The sign-in port (SSH) is opened from anywhere; everything else is refused until allowed.
    $this->travel(9)->seconds();
    $ip = $this->getJson("{$this->base}/public-ips/{$ipId}")->assertOk()->assertJsonPath('data.address', $machine['public_ip'])->json('data');
    expect($ip['firewall_rules'])->toHaveCount(1)->and($ip['firewall_rules'][0])->toMatchArray(['protocol' => 'tcp', 'start_port' => 22, 'end_port' => 22, 'cidrs' => ['0.0.0.0/0'], 'status' => 'active']);

    $web = $this->postJson("{$this->base}/public-ips/{$ipId}/firewall-rules", ['protocol' => 'tcp', 'start_port' => 80, 'end_port' => 443, 'cidrs' => ['203.0.113.0/24', '198.51.100.7']])
        ->assertCreated()->assertJsonPath('data.status', 'adding')->assertJsonPath('data.cidrs', ['203.0.113.0/24', '198.51.100.7/32'])->json('data.id');
    $this->postJson("{$this->base}/public-ips/{$ipId}/firewall-rules", ['protocol' => 'tcp', 'start_port' => 80, 'end_port' => 443, 'cidrs' => ['203.0.113.0/24', '198.51.100.7']])
        ->assertUnprocessable()->assertJsonValidationErrors(['start_port' => 'already there']);
    $this->postJson("{$this->base}/public-ips/{$ipId}/firewall-rules", ['protocol' => 'icmp', 'start_port' => 8])->assertUnprocessable()->assertJsonValidationErrors('start_port');
    $this->postJson("{$this->base}/public-ips/{$ipId}/firewall-rules", ['protocol' => 'udp', 'start_port' => 53, 'cidrs' => ['10.0.0.300/8']])->assertUnprocessable()->assertJsonValidationErrors('cidrs.0');
    $this->deleteJson("{$this->base}/firewall-rules/{$web}")->assertStatus(409);   // still being added
    $this->travel(9)->seconds();
    $this->getJson("{$this->base}/public-ips/{$ipId}")->assertJsonPath('data.firewall_rules.1.status', 'active');
    $this->deleteJson("{$this->base}/firewall-rules/{$web}")->assertOk()->assertJsonPath('data.status', 'deleting');
    $this->travel(9)->seconds();
    $this->getJson("{$this->base}/public-ips/{$ipId}")->assertJsonCount(1, 'data.firewall_rules');

    // Destroyed: the IP goes back to the cloud, its rules with it.
    $this->deleteJson("{$this->base}/virtual-machines/{$id}", ['confirm_name' => 'web-prod-01'])->assertOk();
    $this->travel(9)->seconds();
    $this->getJson("{$this->base}/virtual-machines/{$id}")->assertJsonPath('data.status', 'destroyed');
    $this->travel(9)->seconds();
    $this->artisan('platform:networks:sync')->assertSuccessful();
    expect(DB::table('public_ips')->where('id', $ipId)->value('status'))->toBe('released')
        ->and(DB::table('firewall_rules')->where('public_ip_id', $ipId)->where('status', '!=', 'deleted')->count())->toBe(0)
        ->and(DB::table('sim_public_ips')->where('id', DB::table('public_ips')->where('id', $ipId)->value('provider_ip_id'))->value('state'))->toBe('Released');
});

it('acquires extra public IPs on a network, billed per IP, forwards their ports to the network\'s machines, and releases them', function (): void {
    $machine = $this->postJson("{$this->base}/virtual-machines", order(['public_ipv4' => false]))->assertCreated()->json('data');
    $this->travel(9)->seconds();
    $this->getJson("{$this->base}/virtual-machines/{$machine['id']}")->assertJsonPath('data.status', 'running');
    $network = $machine['network']['id'];

    $ip = $this->postJson("{$this->base}/networks/{$network}/public-ips")->assertCreated()->assertJsonPath('data.extra', true)->assertJsonPath('data.status', 'acquiring')->json('data.id');
    $this->travel(9)->seconds();
    $shown = $this->getJson("{$this->base}/public-ips/{$ip}")->assertJsonPath('data.status', 'ready')->json('data');
    // Its requester hears it is theirs (an extra IP; a machine's own comes in the machine's email).
    expect($this->owner->notifications()->where('data->title', "New public IP {$shown['address']}")->count())->toBe(1);
    expect($shown['address'])->toStartWith('103.21.58.')
        ->and(collect($this->sent)->filter(fn (Request $r) => str_ends_with($r->url(), '/resources') && $r['external_resource_type'] === 'network.ip_address' && $r['external_resource_id'] === $ip))->toHaveCount(1);
    // The network's source NAT address comes first (read-only), then its IPs.
    $this->getJson("{$this->base}/networks/{$network}/public-ips")->assertJsonCount(2, 'data')->assertJsonPath('data.0.nat', 'source')->assertJsonPath('data.0.source_nat', true)
        ->assertJsonPath('data.1.id', $ip)->assertJsonPath('data.1.nat', null);
    // The Public IPs page: every network's, with where each is.
    $this->getJson("{$this->base}/public-ips")->assertOk()->assertJsonCount(2, 'data')->assertJsonPath('data.1.network.id', $network)
        ->assertJsonPath('data.1.network.region.name', 'Mumbai 1')->assertJsonPath('data.1.virtual_machine', null);
    $this->getJson("{$this->base}/public-ips?project_id=".Str::uuid7())->assertJsonCount(0, 'data');

    // Port forwarding: public 8080 → the machine's 80; overlapping public ports and machines elsewhere refused.
    $this->postJson("{$this->base}/public-ips/{$ip}/port-forwarding-rules", ['protocol' => 'tcp', 'public_start' => 8080, 'private_start' => 80, 'virtual_machine_id' => $machine['id']])
        ->assertCreated()->assertJsonPath('data.private_end', 80)->assertJsonPath('data.virtual_machine.name', 'web-prod-01');
    $this->postJson("{$this->base}/public-ips/{$ip}/port-forwarding-rules", ['protocol' => 'tcp', 'public_start' => 8000, 'public_end' => 8100, 'private_start' => 8000, 'virtual_machine_id' => $machine['id']])
        ->assertUnprocessable()->assertJsonValidationErrors(['public_start' => '8080 is already forwarded']);
    $this->postJson("{$this->base}/public-ips/{$ip}/port-forwarding-rules", ['protocol' => 'tcp', 'public_start' => 9000, 'public_end' => 9009, 'private_start' => 3000, 'private_end' => 3005, 'virtual_machine_id' => $machine['id']])
        ->assertUnprocessable()->assertJsonValidationErrors(['private_end' => 'as many ports as the public range (10)']);
    $this->postJson("{$this->base}/public-ips/{$ip}/port-forwarding-rules", ['protocol' => 'udp', 'public_start' => 53, 'private_start' => 53, 'virtual_machine_id' => (string) Str::uuid()])
        ->assertUnprocessable()->assertJsonValidationErrors(['virtual_machine_id' => 'this IP\'s network']);
    $this->travel(9)->seconds();
    $forward = $this->getJson("{$this->base}/public-ips/{$ip}")->assertJsonPath('data.port_forwarding_rules.0.status', 'active')->json('data.port_forwarding_rules.0.id');
    expect(DB::table('sim_port_forwarding_rules')->where('state', 'Active')->count())->toBe(1);
    // Edit: the machine and private ports; the public ports stay.
    $this->patchJson("{$this->base}/port-forwarding-rules/{$forward}", ['virtual_machine_id' => (string) Str::uuid(), 'private_start' => 81])->assertUnprocessable()->assertJsonValidationErrors('virtual_machine_id');
    $this->patchJson("{$this->base}/port-forwarding-rules/{$forward}", ['virtual_machine_id' => $machine['id'], 'private_start' => 8081])->assertOk()->assertJsonPath('data.private_start', 8081)->assertJsonPath('data.private_end', 8081);
    expect(DB::table('sim_port_forwarding_rules')->where('state', 'Active')->value('private_start'))->toBe(8081);
    $this->deleteJson("{$this->base}/port-forwarding-rules/{$forward}")->assertOk()->assertJsonPath('data.status', 'deleting');

    // A machine's own IP is released with the machine; an extra one by hand, and its billing ends.
    $this->deleteJson("{$this->base}/public-ips/{$ip}")->assertOk()->assertJsonPath('data.status', 'releasing');
    $this->travel(9)->seconds();
    $this->artisan('platform:networks:sync')->assertSuccessful();
    expect(DB::table('public_ips')->where('id', $ip)->value('status'))->toBe('released')
        ->and(DB::table('public_ips')->where('id', $ip)->value('billing_ended_at'))->not->toBeNull()
        ->and(collect($this->sent)->filter(fn (Request $r) => str_ends_with($r->url(), '/resource-events') && $r['type'] === 'terminated' && $r['external_resource_id'] === $ip))->toHaveCount(1);
});

it('points an extra IP at a machine by static NAT, then only firewall rules, and turns it off again', function (): void {
    $machine = $this->postJson("{$this->base}/virtual-machines", order(['public_ipv4' => false]))->assertCreated()->json('data');
    $this->travel(9)->seconds();
    $this->getJson("{$this->base}/virtual-machines/{$machine['id']}")->assertJsonPath('data.status', 'running');
    $ip = $this->postJson("{$this->base}/networks/{$machine['network']['id']}/public-ips")->assertCreated()->json('data.id');
    $this->travel(9)->seconds();
    $address = $this->getJson("{$this->base}/public-ips/{$ip}")->assertJsonPath('data.status', 'ready')->json('data.address');

    $this->postJson("{$this->base}/public-ips/{$ip}/static-nat", ['virtual_machine_id' => $machine['id']])->assertOk()->assertJsonPath('data.nat', 'static')
        ->assertJsonPath('data.virtual_machine.id', $machine['id']);
    expect(Machine::query()->findOrFail($machine['id'])->public_ip)->toBe($address)
        ->and(DB::table('sim_public_ips')->where('address', $address)->value('virtual_machine_id'))->toBe(Machine::query()->findOrFail($machine['id'])->provider_vm_id);
    $this->postJson("{$this->base}/public-ips/{$ip}/port-forwarding-rules", ['protocol' => 'tcp', 'public_start' => 22, 'private_start' => 22, 'virtual_machine_id' => $machine['id']])
        ->assertUnprocessable()->assertJsonValidationErrors(['public_start' => 'static NAT']);
    $this->postJson("{$this->base}/public-ips/{$ip}/firewall-rules", ['protocol' => 'tcp', 'start_port' => 22])->assertCreated();

    $this->deleteJson("{$this->base}/public-ips/{$ip}/static-nat")->assertOk()->assertJsonPath('data.busy', true);
    $this->travel(9)->seconds();
    $this->getJson("{$this->base}/public-ips/{$ip}")->assertJsonPath('data.nat', null)->assertJsonPath('data.virtual_machine', null);
    expect(Machine::query()->findOrFail($machine['id'])->public_ip)->toBeNull();
    $this->deleteJson("{$this->base}/public-ips/{$ip}/static-nat")->assertConflict();
});

it('load balances a public port of an extra IP between machines of the network, which join and leave by jobs', function (): void {
    $a = $this->postJson("{$this->base}/virtual-machines", order(['public_ipv4' => false]))->assertCreated()->json('data');
    $this->travel(9)->seconds();
    $this->getJson("{$this->base}/virtual-machines/{$a['id']}")->assertJsonPath('data.status', 'running');
    $b = $this->postJson("{$this->base}/virtual-machines", order(['name' => 'web-prod-02', 'public_ipv4' => false, 'network_id' => $a['network']['id']]))->assertCreated()->json('data');
    $c = $this->postJson("{$this->base}/virtual-machines", order(['name' => 'web-prod-03', 'public_ipv4' => false, 'network_id' => $a['network']['id']]))->assertCreated()->json('data');
    $this->travel(9)->seconds();
    $this->getJson("{$this->base}/virtual-machines/{$b['id']}")->assertJsonPath('data.status', 'running');
    $this->getJson("{$this->base}/virtual-machines/{$c['id']}")->assertJsonPath('data.status', 'running');
    $ip = $this->postJson("{$this->base}/networks/{$a['network']['id']}/public-ips")->assertCreated()->json('data.id');
    $this->travel(9)->seconds();
    $this->getJson("{$this->base}/public-ips/{$ip}")->assertJsonPath('data.status', 'ready');

    $this->postJson("{$this->base}/public-ips/{$ip}/load-balancers", ['name' => 'web', 'public_port' => 80, 'virtual_machine_ids' => [$a['id'], $b['id']]])->assertConflict();   // service off
    DB::table('cloud_services')->where('key', 'load_balancers')->update(['is_enabled' => true]);
    $hour = Extra::query()->create(['code' => 'lb_hour', 'kind' => Extra::CLOUD_UNIT, 'name' => 'Load balancer', 'quantity_basis' => 'machine', 'is_enabled' => true,
        'cloudbill_offering' => 'cloud.unit.lb_hour', 'cloudbill_charge_type' => 'usage', 'cloudbill_meter' => 'network.lb.hours', 'price_unit' => 'hour']);
    DB::table('cloud_service_charges')->where('service_key', 'load_balancers')->where('unit', 'lb_hour')->update(['extra_id' => $hour->id]);
    $this->rates['cloud.unit.lb_hour|'] = '0.90';
    $this->getJson("{$this->base}/public-ips/{$ip}")->assertJsonPath('data.load_balancers_billed', true)->assertJsonPath('data.load_balancer_price.amount.amount', '0.90');
    $lb = $this->postJson("{$this->base}/public-ips/{$ip}/load-balancers", ['name' => 'web', 'public_port' => 80, 'virtual_machine_ids' => [$a['id'], $b['id']]])
        ->assertCreated()->assertJsonPath('data.algorithm', 'roundrobin')->assertJsonPath('data.private_port', 80)->assertJsonPath('data.machines.0.status', 'waiting')->json('data.id');
    $this->postJson("{$this->base}/public-ips/{$ip}/port-forwarding-rules", ['protocol' => 'tcp', 'public_start' => 80, 'private_start' => 80, 'virtual_machine_id' => $c['id']])
        ->assertUnprocessable()->assertJsonValidationErrors(['public_start' => 'load balanced']);
    $this->postJson("{$this->base}/public-ips/{$ip}/load-balancers", ['name' => 'web2', 'public_port' => 80, 'virtual_machine_ids' => [$c['id']]])
        ->assertUnprocessable()->assertJsonValidationErrors(['public_port' => 'already in use']);
    $this->travel(9)->seconds();
    $this->getJson("{$this->base}/public-ips/{$ip}")->assertJsonPath('data.load_balancers.0.status', 'active');   // active; its machines are being assigned
    expect($this->owner->notifications()->where('data->title', 'Load balancer web is ready')->count())->toBe(1);
    $this->travel(9)->seconds();
    $this->getJson("{$this->base}/public-ips/{$ip}")->assertJsonPath('data.load_balancers.0.machines.0.status', 'active')->assertJsonPath('data.load_balancers.0.machines.1.status', 'active');
    expect(DB::table('sim_load_balancer_members')->count())->toBe(2);

    $this->postJson("{$this->base}/load-balancers/{$lb}/machines", ['virtual_machine_id' => $c['id']])->assertCreated();
    $this->deleteJson("{$this->base}/load-balancers/{$lb}/machines/{$a['id']}")->assertOk();
    $this->travel(9)->seconds();
    $this->getJson("{$this->base}/public-ips/{$ip}")->assertJsonCount(2, 'data.load_balancers.0.machines');
    expect(DB::table('sim_load_balancer_members')->pluck('virtual_machine_id')->sort()->values()->all())
        ->toBe(Machine::query()->whereIn('id', [$b['id'], $c['id']])->pluck('provider_vm_id')->sort()->values()->all());

    // Edit: name and algorithm (ports stay).
    $this->patchJson("{$this->base}/load-balancers/{$lb}", ['name' => 'web', 'algorithm' => 'random'])->assertUnprocessable()->assertJsonValidationErrors('algorithm');
    $this->patchJson("{$this->base}/load-balancers/{$lb}", ['name' => 'web-lb', 'algorithm' => 'leastconn'])->assertOk()->assertJsonPath('data.name', 'web-lb')->assertJsonPath('data.algorithm', 'leastconn');
    expect(DB::table('sim_load_balancers')->where('id', DB::table('load_balancers')->where('id', $lb)->value('provider_lb_id'))->value('algorithm'))->toBe('leastconn');

    // Sticky sessions: one policy at a time; a change removes the old one, then applies the new one.
    $this->putJson("{$this->base}/load-balancers/{$lb}/stickiness", ['method' => 'AppCookie'])->assertUnprocessable()->assertJsonValidationErrors('cookie_name');
    $this->putJson("{$this->base}/load-balancers/{$lb}/stickiness", ['method' => 'SourceBased', 'expire' => '30m', 'table_size' => '200k'])->assertOk()
        ->assertJsonPath('data.stickiness.method', 'SourceBased')->assertJsonPath('data.stickiness.status', 'applying')->assertJsonPath('data.stickiness.params', ['expire' => '30m', 'tablesize' => '200k']);
    $this->deleteJson("{$this->base}/load-balancers/{$lb}")->assertConflict();   // busy changing
    $this->travel(9)->seconds();
    $this->getJson("{$this->base}/public-ips/{$ip}")->assertJsonPath('data.load_balancers.0.stickiness.status', 'active');
    expect(DB::table('sim_lb_stickiness_policies')->where('state', 'Active')->value('method'))->toBe('SourceBased');
    $this->putJson("{$this->base}/load-balancers/{$lb}/stickiness", ['method' => 'LbCookie', 'cookie_name' => 'SRV'])->assertOk()->assertJsonPath('data.stickiness.status', 'removing');
    $this->travel(9)->seconds();
    $this->getJson("{$this->base}/public-ips/{$ip}")->assertJsonPath('data.load_balancers.0.stickiness.status', 'applying');
    $this->travel(9)->seconds();
    $this->getJson("{$this->base}/public-ips/{$ip}")->assertJsonPath('data.load_balancers.0.stickiness.method', 'LbCookie')->assertJsonPath('data.load_balancers.0.stickiness.status', 'active');
    expect(DB::table('sim_lb_stickiness_policies')->where('state', 'Active')->pluck('method')->all())->toBe(['LbCookie']);
    $this->putJson("{$this->base}/load-balancers/{$lb}/stickiness", ['method' => 'none'])->assertOk();
    $this->travel(9)->seconds();
    $this->getJson("{$this->base}/public-ips/{$ip}")->assertJsonPath('data.load_balancers.0.stickiness', null);
    expect(DB::table('sim_lb_stickiness_policies')->where('state', 'Active')->count())->toBe(0);

    expect(collect($this->sent)->filter(fn (Request $r) => str_ends_with($r->url(), '/resources') && $r['external_resource_type'] === 'network.load_balancer' && $r['external_resource_id'] === $lb))->toHaveCount(1);
    $this->deleteJson("{$this->base}/load-balancers/{$lb}")->assertOk()->assertJsonPath('data.status', 'deleting');
    $this->travel(9)->seconds();
    $this->getJson("{$this->base}/public-ips/{$ip}")->assertJsonCount(0, 'data.load_balancers');
    $this->artisan('platform:networks:sync')->assertSuccessful();
    expect(collect($this->sent)->filter(fn (Request $r) => str_ends_with($r->url(), '/resource-events') && $r['type'] === 'terminated' && $r['external_resource_id'] === $lb))->toHaveCount(1);
});

it('creates an organization\'s resources in its own cloud account, made once on first use', function (): void {
    $first = $this->postJson("{$this->base}/virtual-machines", order(['public_ipv4' => false]))->assertCreated()->json('data.id');
    $second = $this->postJson("{$this->base}/virtual-machines", order(['name' => 'web-prod-02', 'public_ipv4' => false]))->assertCreated()->json('data.id');
    $accounts = DB::table('cloud_accounts')->get();
    expect($accounts)->toHaveCount(1)->and($accounts[0]->organization_id)->toBe($this->org)
        ->and($accounts[0]->provider_account)->toStartWith('org-')->and(DB::table('sim_accounts')->pluck('name')->all())->toBe([$accounts[0]->provider_account]);
    foreach ([$first, $second] as $id) {
        expect(DB::table('sim_virtual_machines')->where('id', Machine::query()->findOrFail($id)->provider_vm_id)->value('account'))->toBe($accounts[0]->provider_account);
    }
    expect(DB::table('sim_networks')->where('id', Network::query()->where('organization_id', $this->org)->value('provider_network_id'))->value('account'))->toBe($accounts[0]->provider_account);
});

it('runs remote access VPN on a network of the organization\'s own account, for its VPN users only', function (): void {
    $machine = $this->postJson("{$this->base}/virtual-machines", order(['public_ipv4' => false]))->assertCreated()->json('data');
    $this->travel(9)->seconds();
    $this->getJson("{$this->base}/virtual-machines/{$machine['id']}")->assertJsonPath('data.status', 'running');
    $network = $machine['network']['id'];
    $mumbai = Region::query()->where('code', 'in-mum-1')->value('id');
    $this->getJson("{$this->base}/networks/{$network}/remote-access-vpn")->assertOk()->assertJsonPath('data.available', true)->assertJsonPath('data.vpn', null)->assertJsonPath('data.offered', false);
    $this->postJson("{$this->base}/networks/{$network}/remote-access-vpn")->assertConflict();   // the service is off

    DB::table('cloud_services')->where('key', 'vpn_remote_access')->update(['is_enabled' => true]);
    $hour = Extra::query()->create(['code' => 'vpn_hour', 'kind' => Extra::CLOUD_UNIT, 'name' => 'Remote access VPN', 'quantity_basis' => 'machine', 'is_enabled' => true,
        'cloudbill_offering' => 'cloud.unit.vpn_hour', 'cloudbill_charge_type' => 'usage', 'cloudbill_meter' => 'network.ravpn.hours', 'price_unit' => 'hour']);
    DB::table('cloud_service_charges')->where('service_key', 'vpn_remote_access')->where('unit', 'vpn_hour')->update(['extra_id' => $hour->id]);
    $this->rates['cloud.unit.vpn_hour|'] = '1.10';
    $this->postJson("{$this->base}/networks/{$network}/remote-access-vpn", ['ip_range' => 'bad'])->assertUnprocessable()->assertJsonValidationErrors('ip_range');
    $vpn = $this->postJson("{$this->base}/networks/{$network}/remote-access-vpn", ['ip_range' => '10.9.9.1-10.9.9.20'])->assertCreated()->assertJsonPath('data.status', 'creating')->json('data.id');
    $this->travel(9)->seconds();
    $state = $this->getJson("{$this->base}/networks/{$network}/remote-access-vpn")->assertJsonPath('data.vpn.status', 'ready')->assertJsonPath('data.vpn.ip_range', '10.9.9.1-10.9.9.20')
        ->assertJsonPath('data.billed', true)->json('data.vpn');
    expect($state['preshared_key'])->not->toBeEmpty()->and($state['public_ip'])->toBe(Network::query()->findOrFail($network)->source_nat_ip)
        ->and(DB::table('remote_access_vpns')->where('id', $vpn)->value('preshared_key'))->not->toBe($state['preshared_key'])   // encrypted
        ->and(collect($this->sent)->filter(fn (Request $r) => str_ends_with($r->url(), '/resources') && $r['external_resource_type'] === 'network.remote_access_vpn'))->toHaveCount(1);

    // VPN users belong to the organization's own account.
    $this->postJson("{$this->base}/vpn-users", ['region_id' => $mumbai, 'username' => 'alice', 'password' => 'short'])->assertUnprocessable()->assertJsonValidationErrors('password');
    $alice = $this->postJson("{$this->base}/vpn-users", ['region_id' => $mumbai, 'username' => 'alice', 'password' => 'a-strong-secret'])->assertCreated()->assertJsonPath('data.status', 'adding')->json('data.id');
    $this->postJson("{$this->base}/vpn-users", ['region_id' => $mumbai, 'username' => 'alice', 'password' => 'another-secret'])->assertUnprocessable()->assertJsonValidationErrors('username');
    $this->travel(9)->seconds();
    $this->getJson("{$this->base}/vpn-users")->assertJsonPath('data.0.username', 'alice')->assertJsonPath('data.0.status', 'active')->assertJsonMissingPath('data.0.password');
    expect(DB::table('sim_vpn_users')->where('username', 'alice')->value('account'))->toBe(DB::table('cloud_accounts')->value('provider_account'));
    $this->getJson("{$this->base}/remote-access-vpns")->assertJsonPath('data.0.on.name', Network::query()->findOrFail($network)->name)->assertJsonPath('meta.offered', true);

    $this->deleteJson("{$this->base}/vpn-users/{$alice}")->assertOk()->assertJsonPath('data.status', 'removing');
    $this->deleteJson("{$this->base}/remote-access-vpns/{$vpn}")->assertOk()->assertJsonPath('data.status', 'deleting');
    $this->travel(9)->seconds();
    $this->getJson("{$this->base}/vpn-users")->assertJsonCount(0, 'data');
    $this->getJson("{$this->base}/networks/{$network}/remote-access-vpn")->assertJsonPath('data.vpn', null);
    $this->artisan('platform:networks:sync')->assertSuccessful();
    expect(collect($this->sent)->filter(fn (Request $r) => str_ends_with($r->url(), '/resource-events') && $r['type'] === 'terminated' && $r['external_resource_id'] === $vpn))->toHaveCount(1);

    // A network made before per-organization accounts can't host it: its VPN users would be another account's.
    Network::query()->whereKey($network)->update(['provider_account' => null]);
    $this->getJson("{$this->base}/networks/{$network}/remote-access-vpn")->assertJsonPath('data.available', false);
    $this->postJson("{$this->base}/networks/{$network}/remote-access-vpn")->assertUnprocessable()->assertJsonValidationErrors(['ip_range' => 'own cloud account']);
});

it('lists work in progress as tasks and says how a watched one ended', function (): void {
    $id = $this->postJson("{$this->base}/virtual-machines", order(['public_ipv4' => false]))->assertCreated()->json('data.id');
    $this->getJson("{$this->base}/tasks")->assertOk()->assertJsonPath('data.running.0.key', "machine:{$id}")
        ->assertJsonPath('data.running.0.label', 'Creating web-prod-01')->assertJsonPath('data.running.0.href', "/virtual-machines/{$id}");
    $this->travel(9)->seconds();
    // The tasks call itself moves the machine along: no sync needed for it to finish.
    $this->getJson("{$this->base}/tasks?watch[]=machine:{$id}&watch[]=machine:someone-elses")->assertOk()->assertJsonCount(0, 'data.running')
        ->assertJsonPath('data.finished', [['key' => "machine:{$id}", 'ok' => true, 'message' => null]]);
    expect(Machine::query()->findOrFail($id)->status->value)->toBe('running');
});

it('attaches one of the region\'s offered ISOs to a machine and detaches it, by jobs', function (): void {
    $id = $this->postJson("{$this->base}/virtual-machines", order(['public_ipv4' => false]))->assertCreated()->json('data.id');
    $this->travel(9)->seconds();
    $this->getJson("{$this->base}/virtual-machines/{$id}")->assertJsonPath('data.status', 'running')->assertJsonPath('data.iso', null);
    $this->getJson("{$this->base}/virtual-machines/{$id}/isos")->assertOk()->assertJsonCount(0, 'data.offered');   // the service is off

    $mumbai = Region::query()->where('code', 'in-mum-1')->value('id');
    DB::table('cloud_services')->where('key', 'isos')->update(['is_enabled' => true]);
    DB::table('region_services')->insert(['id' => (string) Str::uuid7(), 'region_id' => $mumbai, 'service_key' => 'isos', 'settings' => json_encode(['offered_isos' => ['iso-sysrescue']]),
        'created_at' => now(), 'updated_at' => now()]);
    $this->getJson("{$this->base}/virtual-machines/{$id}/isos")->assertJsonPath('data.offered.0.name', 'SystemRescue 11');
    $this->postJson("{$this->base}/virtual-machines/{$id}/iso", ['iso_id' => 'something-else'])->assertUnprocessable()->assertJsonValidationErrors('iso_id');
    $this->postJson("{$this->base}/virtual-machines/{$id}/iso", ['iso_id' => 'iso-sysrescue'])->assertOk()->assertJsonPath('data.status', 'attaching');
    $this->postJson("{$this->base}/virtual-machines/{$id}/iso", ['iso_id' => 'iso-sysrescue'])->assertStatus(409);   // busy
    $this->travel(9)->seconds();
    $this->getJson("{$this->base}/virtual-machines/{$id}")->assertJsonPath('data.iso.status', 'attached')->assertJsonPath('data.iso.name', 'SystemRescue 11');
    expect(DB::table('sim_virtual_machines')->where('id', Machine::query()->findOrFail($id)->provider_vm_id)->value('iso_id'))->toBe('iso-sysrescue');
    $this->deleteJson("{$this->base}/virtual-machines/{$id}/iso")->assertOk()->assertJsonPath('data.status', 'detaching');
    $this->travel(9)->seconds();
    $this->getJson("{$this->base}/virtual-machines/{$id}")->assertJsonPath('data.iso', null);
});

it('backs a machine up on a plan, finds and bills each backup per GB, restores one when stopped, and deletes them when backups go off', function (): void {
    $mumbai = Region::query()->where('code', 'in-mum-1')->value('id');
    $daily = Extra::query()->create(['code' => 'backup_daily', 'kind' => Extra::BACKUP_PLAN, 'name' => 'Daily, kept 7 days', 'quantity_basis' => 'gb', 'sort' => 1, 'is_enabled' => true,
        'cloudbill_offering' => 'cloud.storage.backup.backup_daily', 'cloudbill_charge_type' => 'usage', 'cloudbill_meter' => 'storage.backup.hours', 'price_unit' => 'hour']);
    ProductOffering::query()->create(['product_type' => ProductOffering::BACKUP_PLAN, 'product_id' => $daily->id, 'region_id' => $mumbai, 'offering_id' => 'bo-daily', 'details' => ['name' => 'Daily backup (7 kept)']]);
    $this->rates['cloud.storage.backup.backup_daily|'] = '0.002';
    $id = $this->postJson("{$this->base}/virtual-machines", order(['public_ipv4' => false]))->assertCreated()->json('data.id');
    $this->travel(9)->seconds();
    $this->getJson("{$this->base}/virtual-machines/{$id}")->assertJsonPath('data.status', 'running');
    $this->getJson("{$this->base}/virtual-machines/{$id}/backups")->assertOk()->assertJsonPath('data.status', 'off')->assertJsonPath('data.plans.0.name', 'Daily, kept 7 days')
        ->assertJsonPath('data.plans.0.per_gb.monthly.amount', '1.46')->assertJsonPath('data.plans.0.per_gb.unit', 'hour')->assertJsonPath('data.disk_gb', 40);   // the plan's 40 GB disk

    $this->postJson("{$this->base}/virtual-machines/{$id}/backup-plan", ['backup_plan_id' => $daily->id])->assertOk()->assertJsonPath('data.status', 'enabling');
    $this->travel(9)->seconds();
    $this->getJson("{$this->base}/virtual-machines/{$id}/backups")->assertJsonPath('data.status', 'on');
    $vm = DB::table('sim_virtual_machines')->where('id', Machine::query()->findOrFail($id)->provider_vm_id)->first();
    expect($vm->backup_offering_id)->toBe('bo-daily')->and($vm->backup_interval)->toBe('DAILY');
    $this->deleteJson("{$this->base}/virtual-machines/{$id}", ['confirm_name' => 'web-prod-01'])->assertStatus(409);   // backups first

    // A backup now; one the cloud takes on schedule is found later, and each is billed per GB.
    $this->postJson("{$this->base}/virtual-machines/{$id}/backups")->assertStatus(202)->assertJsonPath('data.status', 'backing_up');
    $this->travel(9)->seconds();
    $taken = $this->getJson("{$this->base}/virtual-machines/{$id}/backups")->assertJsonPath('data.status', 'on')->assertJsonCount(1, 'data.backups')->json('data.backups.0');
    DB::table('sim_backups')->insert(['id' => (string) Str::uuid(), 'virtual_machine_id' => $vm->id, 'size_gb' => 25, 'state' => 'BackedUp', 'created_at' => now(), 'updated_at' => now()]);
    $this->travel(MachineBackups::SYNC_MINUTES + 1)->minutes();
    $this->artisan('platform:machines:sync')->assertSuccessful();
    $this->getJson("{$this->base}/virtual-machines/{$id}/backups")->assertJsonCount(2, 'data.backups');
    // Each one found (a daily plan): the machine's creator hears it completed.
    expect($this->owner->notifications()->where('data->title', 'Backup of web-prod-01 completed')->count())->toBe(2);
    $registered = collect($this->sent)->filter(fn (Request $r) => str_ends_with($r->url(), '/resources') && $r['external_resource_type'] === 'storage.backup');
    expect($registered)->toHaveCount(2)->and($registered->pluck('quantity')->map(fn ($q) => (int) $q)->sort()->values()->all())->toBe([$taken['size_gb'], 25]);

    // Restore needs the machine stopped.
    $this->postJson("{$this->base}/backups/{$taken['id']}/restore")->assertStatus(409);
    $this->postJson("{$this->base}/virtual-machines/{$id}/stop")->assertOk();
    $this->travel(9)->seconds();
    $this->getJson("{$this->base}/virtual-machines/{$id}")->assertJsonPath('data.status', 'stopped');
    $this->postJson("{$this->base}/backups/{$taken['id']}/restore")->assertOk()->assertJsonPath('data.status', 'restoring');
    $this->travel(9)->seconds();
    $this->getJson("{$this->base}/virtual-machines/{$id}/backups")->assertJsonPath('data.backups.1.status', 'ready');

    // The organization's list; one disk of a backup back as a new volume, attached and billed hourly.
    $this->getJson("{$this->base}/backups")->assertOk()->assertJsonCount(2, 'data')->assertJsonPath('data.0.machine.name', 'web-prod-01');
    $disks = $this->getJson("{$this->base}/backups/{$taken['id']}/disks")->assertOk()->json('data');
    expect(collect($disks)->pluck('type')->all())->toContain('ROOT');
    $this->postJson("{$this->base}/backups/{$taken['id']}/restore-volume", ['volume_id' => 'nope', 'virtual_machine_id' => $id])->assertUnprocessable()->assertJsonValidationErrors('volume_id');
    $this->postJson("{$this->base}/backups/{$taken['id']}/restore-volume", ['volume_id' => $disks[0]['id'], 'virtual_machine_id' => $id])->assertOk()->assertJsonPath('data.status', 'restoring');
    $this->travel(9)->seconds();
    $this->getJson("{$this->base}/virtual-machines/{$id}/backups");
    $restored = Volume::query()->where('machine_id', $id)->where('kind', 'data')->sole();
    expect($restored->status->value)->toBe('attached')->and($restored->size_gb)->toBe($disks[0]['size_gb']);
    Http::assertSent(fn (Request $r): bool => str_ends_with($r->url(), '/resources') && $r['external_resource_type'] === 'storage.volume' && $r['external_resource_id'] === $restored->id);

    // Off: the backups go, their charges end.
    $this->deleteJson("{$this->base}/virtual-machines/{$id}/backup-plan")->assertOk()->assertJsonPath('data.status', 'disabling');
    $this->travel(9)->seconds();
    $this->getJson("{$this->base}/virtual-machines/{$id}/backups")->assertJsonPath('data.status', 'off')->assertJsonCount(0, 'data.backups');
    expect(collect($this->sent)->filter(fn (Request $r) => str_ends_with($r->url(), '/resource-events') && $r['type'] === 'terminated' && str_contains((string) $r['external_resource_type'], 'storage.backup')))->toHaveCount(2);
});

it('meters bandwidth from the counters each hour, bills outbound past the plan\'s included GB as CloudBill usage, and ends with the machine', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-12-04 12:30:00', 'UTC'));
    $this->artisan('platform:machines:bandwidth', ['--hour' => '2026-12-04T12:00'])->assertFailed();   // not over yet
    expect(MachineBandwidth::gb(1048576))->toBe('1.000000')->and(MachineBandwidth::gb(1572864))->toBe('1.500000')->and(MachineBandwidth::gb(1))->toBe('0.000000');
    Size::query()->where('code', 'starter')->update(['included_traffic_gb' => 1]);
    $out = Extra::query()->create(['code' => 'bandwidth_out', 'kind' => Extra::CLOUD_UNIT, 'name' => 'Outbound traffic', 'quantity_basis' => 'gb', 'is_enabled' => true,
        'cloudbill_offering' => 'cloud.unit.bandwidth_out', 'cloudbill_charge_type' => 'usage', 'cloudbill_meter' => 'network.bandwidth.out.gb', 'price_unit' => 'GB']);
    DB::table('cloud_service_charges')->where('service_key', 'outbound_traffic')->where('unit', 'gb_out')->update(['extra_id' => $out->id]);   // inbound stays free
    DB::table('cloud_services')->where('key', 'outbound_traffic')->update(['is_enabled' => true]);
    $id = $this->postJson("{$this->base}/virtual-machines", order(['public_ipv4' => false]))->assertCreated()->json('data.id');
    $this->travel(9)->seconds();
    $this->getJson("{$this->base}/virtual-machines/{$id}")->assertJsonPath('data.status', 'running');

    // Counters (KB): 1 GB before the hour; +1.5 GB, a reset to 0.25 GB (a restart), +0.25 GB → 2 GB out in the hour, 1 GB of it included.
    $hour = CarbonImmutable::parse('2026-12-04 10:00:00', 'UTC');
    $gb = 1048576;
    foreach ([['09:58', 0, $gb], ['10:10', 100, (int) (2.5 * $gb)], ['10:30', 150, $gb / 4], ['10:50', 300, $gb / 2]] as [$at, $in, $o]) {
        DB::table('machine_metrics')->insert(['machine_id' => $id, 'sampled_at' => "2026-12-04 {$at}:00+00", 'cpu_percent' => 1, 'memory_used_mb' => 1, 'memory_total_mb' => 2, 'disk_read_kb' => 0, 'disk_write_kb' => 0, 'net_in_kb' => $in, 'net_out_kb' => $o]);
    }
    expect(MachineBandwidth::traffic($id, $hour))->toBe([300, 2 * $gb]);
    $this->artisan('platform:machines:bandwidth', ['--hour' => '2026-12-04T10:00'])->assertSuccessful();
    $row = DB::table('machine_traffic')->where('machine_id', $id)->sole();
    expect((int) $row->out_kb)->toBe(2 * $gb)->and((int) $row->billable_out_kb)->toBe($gb)->and($row->reported_at)->not->toBeNull();
    $usage = collect($this->sent)->filter(fn (Request $r) => str_ends_with($r->url(), '/usage-events'))->values();
    expect($usage)->toHaveCount(1)->and($usage[0]['quantity'])->toBe('1.000000')->and($usage[0]['meter'])->toBe('network.bandwidth.out.gb')
        ->and($usage[0]['resource'])->toBe(['type' => 'network.bandwidth', 'external_id' => "{$id}:out"])->and($usage[0]['event_id'])->toBe("bandwidth:{$id}:out:2026120410");
    expect(collect($this->sent)->filter(fn (Request $r) => str_ends_with($r->url(), '/resources') && $r['external_resource_type'] === 'network.bandwidth'))->toHaveCount(1);
    // Inbound isn't charged here: nothing sent for it. A second run of the same hour changes nothing.
    $this->artisan('platform:machines:bandwidth', ['--hour' => '2026-12-04T10:00'])->assertSuccessful();
    expect(collect($this->sent)->filter(fn (Request $r) => str_ends_with($r->url(), '/usage-events')))->toHaveCount(1);

    // Destroyed: its bandwidth resource ends once its hours are reported.
    $this->deleteJson("{$this->base}/virtual-machines/{$id}", ['confirm_name' => 'web-prod-01'])->assertOk();
    $this->travel(9)->seconds();
    $this->getJson("{$this->base}/virtual-machines/{$id}")->assertJsonPath('data.status', 'destroyed');
    $this->artisan('platform:machines:bandwidth', ['--hour' => '2026-12-04T11:00'])->assertSuccessful();
    expect(collect($this->sent)->filter(fn (Request $r) => str_ends_with($r->url(), '/resource-events') && $r['type'] === 'terminated' && $r['external_resource_id'] === "{$id}:out"))->toHaveCount(1);
});

it('creates L2 networks without a range, joins shared networks for free, and gives neither a public IPv4', function (): void {
    $mumbai = Region::query()->where('code', 'in-mum-1')->sole();
    $l2Offering = DB::table('sim_network_offerings')->where('code', 'l2-standard')->value('id');
    $l2 = NetworkOffering::query()->create(['kind' => NetworkOffering::L2, 'code' => 'l2', 'name' => 'L2 network', 'services' => [], 'egress_default_allow' => true, 'is_enabled' => true,
        'cloudbill_offering' => 'cloud.network.type.isolated-standard', 'cloudbill_charge_type' => 'usage', 'cloudbill_meter' => 'network.network.hours', 'price_unit' => 'hour']);
    $this->rates['cloud.network.type.l2|'] = '0.80';
    ProductOffering::query()->create(['product_type' => ProductOffering::NETWORK_TYPE, 'product_id' => $l2->id, 'region_id' => $mumbai->id, 'offering_id' => $l2Offering, 'details' => ['name' => 'L2 network']]);
    $sharedNetwork = DB::table('sim_networks')->where('guest_type', 'Shared')->where('zone_id', $mumbai->provider_zone_id)->value('id');
    $shared = NetworkOffering::query()->create(['kind' => NetworkOffering::SHARED, 'code' => 'shared-public', 'name' => 'Shared public', 'services' => [], 'egress_default_allow' => true, 'is_enabled' => true]);
    ProductOffering::query()->create(['product_type' => ProductOffering::NETWORK_TYPE, 'product_id' => $shared->id, 'region_id' => $mumbai->id, 'offering_id' => $sharedNetwork, 'details' => ['name' => 'Shared public']]);

    // L2: no range, no router; a machine on it gets no public IPv4.
    $net = $this->postJson("{$this->base}/networks", ['name' => 'lan', 'region_id' => $mumbai->id, 'offering_id' => $l2->id, 'cidr' => '10.9.0.0/24'])->assertCreated()
        ->assertJsonPath('data.kind', 'l2')->assertJsonPath('data.cidr', null)->json('data.id');
    $this->postJson("{$this->base}/virtual-machines", order(['network_id' => $net]))->assertUnprocessable()->assertJsonValidationErrors(['public_ipv4' => 'L2 network']);
    $onL2 = $this->postJson("{$this->base}/virtual-machines", order(['network_id' => $net, 'public_ipv4' => false]))->assertCreated()->json('data.id');

    // Shared: the catalogue lists it without a price; joining makes the project's record once; it can't be deleted.
    expect(collect($this->getJson("{$this->base}/catalog")->json('data.network_offerings'))->firstWhere('kind', 'shared')['name'])->toBe('Shared public');
    $this->postJson("{$this->base}/virtual-machines/estimate", ['size_id' => Size::query()->where('code', 'starter')->value('id'), 'region_id' => $mumbai->id, 'shared_network_type_id' => $shared->id, 'public_ipv4' => false])
        ->assertOk()->assertJsonPath('data.total.amount', '1095.00');   // the machine only: no network price
    $first = $this->postJson("{$this->base}/virtual-machines", order(['name' => 'web-02', 'shared_network_type_id' => $shared->id, 'public_ipv4' => false]))->assertCreated()->json('data.id');
    $this->postJson("{$this->base}/virtual-machines", order(['name' => 'web-03', 'shared_network_type_id' => $shared->id, 'public_ipv4' => false]))->assertCreated();
    $record = Network::query()->where('kind', 'shared')->sole();
    expect($record->provider_network_id)->toBe($sharedNetwork)->and($record->price_reference)->toBeNull()
        ->and(Machine::query()->find($first)->network_id)->toBe($record->id);
    $this->deleteJson("{$this->base}/networks/{$record->id}")->assertStatus(409);
    $this->travel(9)->seconds();
    $this->getJson("{$this->base}/virtual-machines/{$onL2}")->assertJsonPath('data.status', 'running');
    expect(collect($this->sent)->filter(fn (Request $r) => str_ends_with($r->url(), '/resources') && $r['external_resource_type'] === 'network.network' && $r['external_resource_id'] === $record->id))->toHaveCount(0);
});

it('gives a VPC tier its own network ACL on its first rule, keeping outbound open, and adds and deletes rules in number order', function (): void {
    $mumbai = Region::query()->where('code', 'in-mum-1')->value('id');
    $type = NetworkOffering::query()->create(['kind' => NetworkOffering::VPC, 'code' => 'vpc-standard', 'name' => 'Standard VPC', 'services' => [], 'egress_default_allow' => true, 'is_enabled' => true,
        'cloudbill_offering' => 'cloud.network.type.vpc-standard', 'cloudbill_charge_type' => 'usage', 'cloudbill_meter' => 'network.vpc.hours', 'price_unit' => 'hour']);
    ProductOffering::query()->create(['product_type' => ProductOffering::NETWORK_TYPE, 'product_id' => $type->id, 'region_id' => $mumbai, 'offering_id' => 'vpc-default', 'details' => ['name' => 'Default VPC offering']]);
    $this->rates['cloud.network.type.vpc-standard|'] = '1.20';
    DB::table('region_services')->insert(['id' => (string) Str::uuid7(), 'region_id' => $mumbai, 'service_key' => 'vpc',
        'settings' => json_encode(['tier_network_offering' => DB::table('sim_network_offerings')->where('code', 'isolated-standard')->value('id')]), 'created_at' => now(), 'updated_at' => now()]);
    $vpc = $this->postJson("{$this->base}/vpcs", ['name' => 'prod', 'region_id' => $mumbai, 'type_id' => $type->id])->assertCreated()->json('data.id');
    $this->travel(9)->seconds();
    $this->getJson("{$this->base}/vpcs/{$vpc}")->assertJsonPath('data.status', 'ready');
    $web = $this->postJson("{$this->base}/vpcs/{$vpc}/tiers", ['name' => 'web'])->assertCreated()->json('data.id');
    $this->getJson("{$this->base}/networks/{$web}/acl")->assertOk()->assertJsonPath('data.mode', 'allow_all')->assertJsonCount(0, 'data.rules');

    // The first rule: its own list (a job), then the rules and the switch.
    $this->postJson("{$this->base}/networks/{$web}/acl/rules", ['protocol' => 'tcp', 'start_port' => 443, 'cidrs' => ['10.10.2.0/24']])->assertCreated()
        ->assertJsonPath('data.number', 10)->assertJsonPath('data.status', 'waiting');
    $this->postJson("{$this->base}/networks/{$web}/acl/rules", ['protocol' => 'icmp', 'start_port' => 8])->assertUnprocessable()->assertJsonValidationErrors('start_port');
    $this->getJson("{$this->base}/networks/{$web}/acl")->assertJsonPath('data.mode', 'rules')->assertJsonPath('data.rules.1.number', 1000)->assertJsonPath('data.rules.1.direction', 'egress');
    $this->travel(9)->seconds();
    $this->getJson("{$this->base}/networks/{$web}/acl");   // list ready: rules sent, tier switching
    $this->travel(9)->seconds();
    $acl = $this->getJson("{$this->base}/networks/{$web}/acl")->assertJsonPath('data.busy', false)->json('data');
    expect(collect($acl['rules'])->pluck('status')->all())->toBe(['active', 'active']);
    $simTier = DB::table('sim_networks')->where('id', Network::query()->findOrFail($web)->provider_network_id)->first();
    expect($simTier->acl_list_id)->not->toBeNull()->and(DB::table('sim_network_acl_rules')->where('list_id', $simTier->acl_list_id)->where('state', 'Active')->count())->toBe(2);

    // Later rules go straight in; numbers are unique; a rule is deleted by a job.
    $this->postJson("{$this->base}/networks/{$web}/acl/rules", ['number' => 10, 'protocol' => 'all', 'action' => 'deny'])->assertUnprocessable()->assertJsonValidationErrors(['number' => 'already there']);
    $deny = $this->postJson("{$this->base}/networks/{$web}/acl/rules", ['protocol' => 'udp', 'start_port' => 53, 'action' => 'deny', 'direction' => 'egress'])->assertCreated()
        ->assertJsonPath('data.number', 20)->assertJsonPath('data.status', 'adding')->json('data.id');
    $this->travel(9)->seconds();
    $this->getJson("{$this->base}/networks/{$web}/acl")->assertJsonPath('data.rules.1.status', 'active');
    $this->deleteJson("{$this->base}/network-acl-rules/{$deny}")->assertOk()->assertJsonPath('data.status', 'deleting');
    $this->travel(9)->seconds();
    $this->artisan('platform:networks:sync')->assertSuccessful();
    $this->getJson("{$this->base}/networks/{$web}/acl")->assertJsonCount(2, 'data.rules');
});

it('keeps ACL lists on the VPC, switches tiers between them and the built-in defaults, and deletes a list no tier uses', function (): void {
    $mumbai = Region::query()->where('code', 'in-mum-1')->value('id');
    $type = NetworkOffering::query()->create(['kind' => NetworkOffering::VPC, 'code' => 'vpc-standard', 'name' => 'Standard VPC', 'services' => [], 'egress_default_allow' => true, 'is_enabled' => true,
        'cloudbill_offering' => 'cloud.network.type.vpc-standard', 'cloudbill_charge_type' => 'usage', 'cloudbill_meter' => 'network.vpc.hours', 'price_unit' => 'hour']);
    ProductOffering::query()->create(['product_type' => ProductOffering::NETWORK_TYPE, 'product_id' => $type->id, 'region_id' => $mumbai, 'offering_id' => 'vpc-default', 'details' => ['name' => 'Default VPC offering']]);
    $this->rates['cloud.network.type.vpc-standard|'] = '1.20';
    DB::table('region_services')->insert(['id' => (string) Str::uuid7(), 'region_id' => $mumbai, 'service_key' => 'vpc',
        'settings' => json_encode(['tier_network_offering' => DB::table('sim_network_offerings')->where('code', 'isolated-standard')->value('id')]), 'created_at' => now(), 'updated_at' => now()]);
    $vpc = $this->postJson("{$this->base}/vpcs", ['name' => 'prod', 'region_id' => $mumbai, 'type_id' => $type->id])->assertCreated()->json('data.id');
    $this->travel(9)->seconds();
    $web = $this->postJson("{$this->base}/vpcs/{$vpc}/tiers", ['name' => 'web'])->assertCreated()->json('data.id');
    $this->getJson("{$this->base}/vpcs/{$vpc}/acl-lists")->assertOk()->assertJsonCount(2, 'data')->assertJsonPath('data.0.id', 'default_allow')->assertJsonPath('data.0.tiers.0.id', $web);

    $list = $this->postJson("{$this->base}/vpcs/{$vpc}/acl-lists", ['name' => 'web-in', 'description' => 'HTTPS in'])->assertCreated()->assertJsonPath('data.status', 'creating')
        ->assertJsonPath('data.rules.0.number', 1000)->json('data.id');
    $this->postJson("{$this->base}/vpcs/{$vpc}/acl-lists", ['name' => 'web-in'])->assertUnprocessable()->assertJsonValidationErrors(['name' => 'already has']);
    $this->postJson("{$this->base}/acl-lists/{$list}/rules", ['protocol' => 'tcp', 'start_port' => 443])->assertCreated()->assertJsonPath('data.status', 'waiting');
    $this->postJson("{$this->base}/acl-lists/{$list}/rules", ['protocol' => 'tcp', 'start_port' => 22, 'icmp_type' => 8])->assertUnprocessable()->assertJsonValidationErrors('icmp_type');
    $this->postJson("{$this->base}/acl-lists/{$list}/rules", ['protocol' => 'icmp', 'icmp_type' => 8, 'icmp_code' => 0, 'reason' => 'Ping from the office'])->assertCreated()
        ->assertJsonPath('data.icmp_type', 8)->assertJsonPath('data.reason', 'Ping from the office');
    $this->putJson("{$this->base}/networks/{$web}/acl", ['acl_list_id' => $list])->assertOk()->assertJsonPath('data.list.name', 'web-in')->assertJsonPath('data.busy', true);
    $this->travel(9)->seconds();
    $this->getJson("{$this->base}/networks/{$web}/acl");   // ready: rules sent, tier switching
    $this->travel(9)->seconds();
    $this->getJson("{$this->base}/networks/{$web}/acl")->assertJsonPath('data.mode', 'rules')->assertJsonPath('data.busy', false)->assertJsonPath('data.rules.0.status', 'active');
    $simTier = fn () => DB::table('sim_networks')->where('id', Network::query()->findOrFail($web)->provider_network_id)->value('acl_list_id');
    expect($simTier())->toBe(DB::table('network_acl_lists')->where('id', $list)->value('provider_acl_list_id'));
    $this->getJson("{$this->base}/vpcs/{$vpc}/acl-lists")->assertJsonPath('data.2.tiers.0.name', 'web')->assertJsonCount(0, 'data.0.tiers');
    $this->getJson("{$this->base}/acl-lists")->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.name', 'web-in')->assertJsonPath('data.0.vpc.name', 'prod')->assertJsonPath('data.0.tiers.0.name', 'web');

    // Edit: name and description, in the cloud too; names stay unique in the VPC.
    $this->patchJson("{$this->base}/acl-lists/{$list}", ['name' => 'default_deny'])->assertUnprocessable()->assertJsonValidationErrors('name');
    $this->patchJson("{$this->base}/acl-lists/{$list}", ['name' => 'web-inbound', 'description' => 'HTTPS and ping'])->assertOk()
        ->assertJsonPath('data.name', 'web-inbound')->assertJsonPath('data.description', 'HTTPS and ping')->assertJsonPath('data.tiers.0.name', 'web');
    expect(DB::table('sim_network_acl_lists')->where('id', DB::table('network_acl_lists')->where('id', $list)->value('provider_acl_list_id'))->value('name'))->toBe('web-inbound');
    $rule = $this->getJson("{$this->base}/networks/{$web}/acl")->json('data.rules.0');
    $this->patchJson("{$this->base}/network-acl-rules/{$rule['id']}", ['number' => 1000, 'protocol' => 'tcp', 'start_port' => 443])->assertUnprocessable()->assertJsonValidationErrors('number');
    $this->patchJson("{$this->base}/network-acl-rules/{$rule['id']}", ['number' => $rule['number'], 'protocol' => 'tcp', 'start_port' => 8443, 'cidrs' => ['10.0.0.0/8'], 'action' => 'deny'])->assertOk()
        ->assertJsonPath('data.start_port', 8443)->assertJsonPath('data.action', 'deny')->assertJsonPath('data.status', 'active');
    expect(DB::table('sim_network_acl_rules')->where('id', DB::table('network_acl_rules')->where('id', $rule['id'])->value('provider_rule_id'))->value('start_port'))->toBe(8443);

    $this->deleteJson("{$this->base}/acl-lists/{$list}")->assertConflict();   // web uses it
    $this->putJson("{$this->base}/networks/{$web}/acl", ['acl_list_id' => 'default_deny'])->assertOk()->assertJsonPath('data.mode', 'deny_all');
    $this->travel(9)->seconds();
    $this->getJson("{$this->base}/networks/{$web}/acl")->assertJsonPath('data.busy', false);
    expect($simTier())->toBe(SimulatedCloudStack::DEFAULT_DENY_ACL);
    $this->deleteJson("{$this->base}/acl-lists/{$list}")->assertOk()->assertJsonPath('data.status', 'deleting');
    $this->travel(9)->seconds();
    $this->getJson("{$this->base}/vpcs/{$vpc}/acl-lists")->assertJsonCount(2, 'data')->assertJsonPath('data.1.tiers.0.name', 'web');
});

it('runs a site-to-site VPN: the VPC\'s gateway, a customer gateway, and a connection billed per hour until deleted', function (): void {
    $mumbai = Region::query()->where('code', 'in-mum-1')->value('id');
    $type = NetworkOffering::query()->create(['kind' => NetworkOffering::VPC, 'code' => 'vpc-standard', 'name' => 'Standard VPC', 'services' => [], 'egress_default_allow' => true, 'is_enabled' => true,
        'cloudbill_offering' => 'cloud.network.type.vpc-standard', 'cloudbill_charge_type' => 'usage', 'cloudbill_meter' => 'network.vpc.hours', 'price_unit' => 'hour']);
    ProductOffering::query()->create(['product_type' => ProductOffering::NETWORK_TYPE, 'product_id' => $type->id, 'region_id' => $mumbai, 'offering_id' => 'vpc-default', 'details' => ['name' => 'Default VPC offering']]);
    $this->rates['cloud.network.type.vpc-standard|'] = '1.20';
    $vpc = $this->postJson("{$this->base}/vpcs", ['name' => 'prod', 'region_id' => $mumbai, 'type_id' => $type->id])->assertCreated()->json('data.id');
    $this->travel(9)->seconds();
    $this->getJson("{$this->base}/vpcs/{$vpc}")->assertJsonPath('data.status', 'ready');

    $this->postJson("{$this->base}/vpcs/{$vpc}/vpn-gateway")->assertConflict();   // the service is off
    DB::table('cloud_services')->where('key', 'vpn_site_to_site')->update(['is_enabled' => true]);
    $hour = Extra::query()->create(['code' => 'vpn_connection_hour', 'kind' => Extra::CLOUD_UNIT, 'name' => 'Site-to-site VPN connection', 'quantity_basis' => 'machine', 'is_enabled' => true,
        'cloudbill_offering' => 'cloud.unit.vpn_connection_hour', 'cloudbill_charge_type' => 'usage', 'cloudbill_meter' => 'network.vpn.hours', 'price_unit' => 'hour']);
    DB::table('cloud_service_charges')->where('service_key', 'vpn_site_to_site')->where('unit', 'connection_hour')->update(['extra_id' => $hour->id]);
    $this->rates['cloud.unit.vpn_connection_hour|'] = '3.50';

    $this->postJson("{$this->base}/vpcs/{$vpc}/vpn-gateway")->assertCreated()->assertJsonPath('data.status', 'creating');
    $this->postJson("{$this->base}/vpcs/{$vpc}/vpn-gateway")->assertConflict();
    $this->travel(9)->seconds();
    $vpn = $this->getJson("{$this->base}/vpcs/{$vpc}/vpn")->assertOk()->assertJsonPath('data.gateway.status', 'ready')->assertJsonPath('data.connections_billed', true)
        ->assertJsonPath('data.connection_price.amount.amount', '3.50')->json('data');
    expect($vpn['gateway']['public_ip'])->not->toBeNull();

    $this->postJson("{$this->base}/vpn-customer-gateways", ['region_id' => $mumbai, 'name' => 'office', 'gateway' => '203.0.113.10', 'cidrs' => ['192.168.10.0/24'], 'preshared_key' => 'short', 'ike_policy' => 'aes999'])
        ->assertUnprocessable()->assertJsonValidationErrors(['preshared_key', 'ike_policy']);
    $office = $this->postJson("{$this->base}/vpn-customer-gateways", ['region_id' => $mumbai, 'name' => 'office', 'gateway' => '203.0.113.10', 'cidrs' => ['192.168.10.0/24'],
        'preshared_key' => 'a-long-shared-secret', 'ike_policy' => 'aes256-sha256;modp2048', 'ike_version' => 'ikev2'])->assertCreated()->assertJsonMissingPath('data.preshared_key')->json('data.id');
    expect(DB::table('vpn_customer_gateways')->where('id', $office)->value('preshared_key'))->not->toBe('a-long-shared-secret');   // encrypted
    $this->travel(9)->seconds();
    $this->getJson("{$this->base}/vpn-customer-gateways?region_id={$mumbai}")->assertJsonPath('data.0.status', 'ready')->assertJsonPath('data.0.ike_version', 'ikev2');

    $key = DB::table('vpn_customer_gateways')->where('id', $office)->value('preshared_key');
    $this->putJson("{$this->base}/vpn-customer-gateways/{$office}", ['name' => 'office', 'gateway' => '203.0.113.20', 'cidrs' => ['192.168.10.0/24'], 'force_encapsulation' => true])
        ->assertOk()->assertJsonPath('data.status', 'updating')->assertJsonPath('data.gateway', '203.0.113.20')->assertJsonPath('data.force_encapsulation', true);
    expect(DB::table('vpn_customer_gateways')->where('id', $office)->value('preshared_key'))->toBe($key);   // the key stays when not sent
    $this->travel(9)->seconds();
    $this->getJson("{$this->base}/vpn-customer-gateways")->assertJsonPath('data.0.status', 'ready');
    $connection = $this->postJson("{$this->base}/vpcs/{$vpc}/vpn-connections", ['customer_gateway_id' => $office])->assertCreated()->assertJsonPath('data.status', 'creating')->json('data.id');
    $this->postJson("{$this->base}/vpcs/{$vpc}/vpn-connections", ['customer_gateway_id' => $office])->assertUnprocessable()->assertJsonValidationErrors(['customer_gateway_id' => 'already connected']);
    $this->travel(9)->seconds();
    $this->getJson("{$this->base}/vpcs/{$vpc}/vpn")->assertJsonPath('data.connections.0.status', 'connected')->assertJsonPath('data.connections.0.customer_gateway.name', 'office');
    $this->getJson("{$this->base}/site-to-site-vpn")->assertOk()->assertJsonPath('data.0.vpc.name', 'prod')->assertJsonPath('data.0.gateway.status', 'ready')
        ->assertJsonPath('data.0.connections.0.status', 'connected')->assertJsonPath('meta.offered', true);
    expect(collect($this->sent)->filter(fn (Request $r) => str_ends_with($r->url(), '/resources') && $r['external_resource_type'] === 'network.vpn_connection' && $r['offering_reference'] === 'cloud.unit.vpn_connection_hour'))->toHaveCount(1);

    $this->deleteJson("{$this->base}/vpn-customer-gateways/{$office}")->assertConflict();   // connected
    $this->deleteJson("{$this->base}/vpn-gateways/{$vpn['gateway']['id']}")->assertConflict();
    $this->postJson("{$this->base}/vpn-connections/{$connection}/reset")->assertOk()->assertJsonPath('data.status', 'resetting');
    $this->travel(9)->seconds();
    $this->getJson("{$this->base}/vpcs/{$vpc}/vpn")->assertJsonPath('data.connections.0.status', 'connected');
    $this->deleteJson("{$this->base}/vpn-connections/{$connection}")->assertOk()->assertJsonPath('data.status', 'deleting');
    $this->travel(9)->seconds();
    $this->getJson("{$this->base}/vpcs/{$vpc}/vpn")->assertJsonCount(0, 'data.connections');
    expect(collect($this->sent)->filter(fn (Request $r) => str_ends_with($r->url(), '/resource-events') && $r['type'] === 'terminated' && $r['external_resource_id'] === $connection))->toHaveCount(1);
    $this->deleteJson("{$this->base}/vpn-customer-gateways/{$office}")->assertOk()->assertJsonPath('data.status', 'deleting');
    $this->deleteJson("{$this->base}/vpn-gateways/{$vpn['gateway']['id']}")->assertOk()->assertJsonPath('data.status', 'deleting');
    $this->travel(9)->seconds();
    $this->getJson("{$this->base}/vpcs/{$vpc}/vpn")->assertJsonPath('data.gateway', null)->assertJsonCount(0, 'data.customer_gateways');
});

it('gives a VPC a private gateway on an L2 network and routes ranges through it', function (): void {
    $mumbai = Region::query()->where('code', 'in-mum-1')->value('id');
    $type = NetworkOffering::query()->create(['kind' => NetworkOffering::VPC, 'code' => 'vpc-standard', 'name' => 'Standard VPC', 'services' => [], 'egress_default_allow' => true, 'is_enabled' => true,
        'cloudbill_offering' => 'cloud.network.type.vpc-standard', 'cloudbill_charge_type' => 'usage', 'cloudbill_meter' => 'network.vpc.hours', 'price_unit' => 'hour']);
    ProductOffering::query()->create(['product_type' => ProductOffering::NETWORK_TYPE, 'product_id' => $type->id, 'region_id' => $mumbai, 'offering_id' => 'vpc-default', 'details' => ['name' => 'Default VPC offering']]);
    $this->rates['cloud.network.type.vpc-standard|'] = '1.20';
    $l2 = NetworkOffering::query()->create(['kind' => NetworkOffering::L2, 'code' => 'l2', 'name' => 'L2 network', 'services' => [], 'egress_default_allow' => true, 'is_enabled' => true,
        'cloudbill_offering' => 'cloud.network.type.isolated-standard', 'cloudbill_charge_type' => 'usage', 'cloudbill_meter' => 'network.network.hours', 'price_unit' => 'hour']);
    $this->rates['cloud.network.type.l2|'] = '0.80';
    ProductOffering::query()->create(['product_type' => ProductOffering::NETWORK_TYPE, 'product_id' => $l2->id, 'region_id' => $mumbai, 'offering_id' => DB::table('sim_network_offerings')->where('code', 'l2-standard')->value('id'), 'details' => ['name' => 'L2 network']]);
    $vpc = $this->postJson("{$this->base}/vpcs", ['name' => 'prod', 'region_id' => $mumbai, 'type_id' => $type->id, 'cidr' => '10.10.0.0/16'])->assertCreated()->json('data.id');
    $lan = $this->postJson("{$this->base}/networks", ['name' => 'office-link', 'region_id' => $mumbai, 'offering_id' => $l2->id])->assertCreated()->json('data.id');
    $this->travel(9)->seconds();
    $this->getJson("{$this->base}/vpcs/{$vpc}")->assertJsonPath('data.status', 'ready');

    $this->postJson("{$this->base}/vpcs/{$vpc}/private-gateways", ['network_id' => $lan, 'ip_address' => '172.20.0.10', 'gateway' => '172.21.0.1', 'netmask' => '255.255.255.0'])
        ->assertUnprocessable()->assertJsonValidationErrors(['ip_address' => 'same subnet']);
    $this->postJson("{$this->base}/vpcs/{$vpc}/private-gateways", ['network_id' => $lan, 'ip_address' => '172.20.0.10', 'gateway' => '172.20.0.1', 'netmask' => '255.0.255.0'])
        ->assertUnprocessable()->assertJsonValidationErrors('netmask');
    $gw = $this->postJson("{$this->base}/vpcs/{$vpc}/private-gateways", ['network_id' => $lan, 'ip_address' => '172.20.0.10', 'gateway' => '172.20.0.1', 'netmask' => '255.255.255.0', 'source_nat' => true])
        ->assertCreated()->assertJsonPath('data.status', 'creating')->assertJsonPath('data.network.name', 'office-link')->json('data.id');
    $this->postJson("{$this->base}/vpcs/{$vpc}/private-gateways", ['network_id' => $lan, 'ip_address' => '172.20.0.11', 'gateway' => '172.20.0.1', 'netmask' => '255.255.255.0'])
        ->assertUnprocessable()->assertJsonValidationErrors(['network_id' => 'already has']);
    $this->travel(9)->seconds();
    $this->getJson("{$this->base}/vpcs/{$vpc}/private-gateways")->assertJsonPath('data.0.status', 'ready')->assertJsonPath('data.0.source_nat', true);

    $this->postJson("{$this->base}/private-gateways/{$gw}/static-routes", ['cidr' => '10.10.5.0/24'])->assertUnprocessable()->assertJsonValidationErrors(['cidr' => 'overlaps the VPC']);
    $route = $this->postJson("{$this->base}/private-gateways/{$gw}/static-routes", ['cidr' => '192.168.50.7/24'])->assertCreated()->assertJsonPath('data.cidr', '192.168.50.0/24')->json('data.id');
    $this->deleteJson("{$this->base}/private-gateways/{$gw}")->assertConflict();   // routes first
    $this->deleteJson("{$this->base}/vpcs/{$vpc}")->assertConflict();
    $this->travel(9)->seconds();
    $this->getJson("{$this->base}/vpcs/{$vpc}/private-gateways")->assertJsonPath('data.0.routes.0.status', 'active');
    expect(DB::table('sim_static_routes')->where('state', 'Active')->value('cidr'))->toBe('192.168.50.0/24');
    $this->deleteJson("{$this->base}/static-routes/{$route}")->assertOk()->assertJsonPath('data.status', 'deleting');
    $this->travel(9)->seconds();
    $this->getJson("{$this->base}/vpcs/{$vpc}/private-gateways")->assertJsonCount(0, 'data.0.routes');
    $this->deleteJson("{$this->base}/private-gateways/{$gw}")->assertOk()->assertJsonPath('data.status', 'deleting');
    $this->travel(9)->seconds();
    $this->getJson("{$this->base}/vpcs/{$vpc}/private-gateways")->assertJsonCount(0, 'data');
});

it('adds a tier CloudStack\'s way: gateway, netmask and its ACL list', function (): void {
    $mumbai = Region::query()->where('code', 'in-mum-1')->value('id');
    $type = NetworkOffering::query()->create(['kind' => NetworkOffering::VPC, 'code' => 'vpc-standard', 'name' => 'Standard VPC', 'services' => [], 'egress_default_allow' => true, 'is_enabled' => true,
        'cloudbill_offering' => 'cloud.network.type.vpc-standard', 'cloudbill_charge_type' => 'usage', 'cloudbill_meter' => 'network.vpc.hours', 'price_unit' => 'hour']);
    ProductOffering::query()->create(['product_type' => ProductOffering::NETWORK_TYPE, 'product_id' => $type->id, 'region_id' => $mumbai, 'offering_id' => 'vpc-default', 'details' => ['name' => 'Default VPC offering']]);
    $this->rates['cloud.network.type.vpc-standard|'] = '1.20';
    DB::table('region_services')->insert(['id' => (string) Str::uuid7(), 'region_id' => $mumbai, 'service_key' => 'vpc',
        'settings' => json_encode(['tier_network_offering' => DB::table('sim_network_offerings')->where('code', 'isolated-standard')->value('id')]), 'created_at' => now(), 'updated_at' => now()]);
    $vpc = $this->postJson("{$this->base}/vpcs", ['name' => 'prod', 'region_id' => $mumbai, 'type_id' => $type->id, 'cidr' => '10.10.0.0/16'])->assertCreated()->json('data.id');
    $this->travel(9)->seconds();

    $this->postJson("{$this->base}/vpcs/{$vpc}/tiers", ['name' => 'db', 'gateway' => '10.10.4.0', 'netmask' => '255.255.255.0'])->assertUnprocessable()->assertJsonValidationErrors(['gateway' => 'host address']);
    $this->postJson("{$this->base}/vpcs/{$vpc}/tiers", ['name' => 'db', 'gateway' => '10.10.4.1'])->assertUnprocessable()->assertJsonValidationErrors('netmask');
    $db = $this->postJson("{$this->base}/vpcs/{$vpc}/tiers", ['name' => 'db', 'gateway' => '10.10.4.254', 'netmask' => '255.255.255.0', 'acl_list_id' => 'default_deny'])->assertCreated()
        ->assertJsonPath('data.cidr', '10.10.4.0/24')->assertJsonPath('data.gateway', '10.10.4.254')->json('data.id');
    $this->getJson("{$this->base}/networks/{$db}/acl")->assertJsonPath('data.mode', 'deny_all');
    expect(DB::table('sim_networks')->where('id', Network::query()->findOrFail($db)->provider_network_id)->value('acl_list_id'))->toBe(SimulatedCloudStack::DEFAULT_DENY_ACL);
});

it('acquires a VPC public IP for a tier, lists it with the VPC\'s source NAT, forwards ports to the tier\'s machines and leaves inbound rules to the ACL', function (): void {
    $mumbai = Region::query()->where('code', 'in-mum-1')->value('id');
    $type = NetworkOffering::query()->create(['kind' => NetworkOffering::VPC, 'code' => 'vpc-standard', 'name' => 'Standard VPC', 'services' => [], 'egress_default_allow' => true, 'is_enabled' => true,
        'cloudbill_offering' => 'cloud.network.type.vpc-standard', 'cloudbill_charge_type' => 'usage', 'cloudbill_meter' => 'network.vpc.hours', 'price_unit' => 'hour']);
    ProductOffering::query()->create(['product_type' => ProductOffering::NETWORK_TYPE, 'product_id' => $type->id, 'region_id' => $mumbai, 'offering_id' => 'vpc-default', 'details' => ['name' => 'Default VPC offering']]);
    $this->rates['cloud.network.type.vpc-standard|'] = '1.20';
    DB::table('region_services')->insert(['id' => (string) Str::uuid7(), 'region_id' => $mumbai, 'service_key' => 'vpc',
        'settings' => json_encode(['tier_network_offering' => DB::table('sim_network_offerings')->where('code', 'isolated-standard')->value('id')]), 'created_at' => now(), 'updated_at' => now()]);
    $vpc = $this->postJson("{$this->base}/vpcs", ['name' => 'prod', 'region_id' => $mumbai, 'type_id' => $type->id])->assertCreated()->json('data.id');
    $this->travel(9)->seconds();
    $this->getJson("{$this->base}/vpcs/{$vpc}")->assertJsonPath('data.status', 'ready');
    $web = $this->postJson("{$this->base}/vpcs/{$vpc}/tiers", ['name' => 'web'])->assertCreated()->json('data.id');
    $machine = $this->postJson("{$this->base}/virtual-machines", order(['public_ipv4' => false, 'network_id' => $web]))->assertCreated()->json('data.id');
    $this->travel(9)->seconds();
    $this->getJson("{$this->base}/virtual-machines/{$machine}")->assertJsonPath('data.status', 'running');

    $ip = $this->postJson("{$this->base}/networks/{$web}/public-ips")->assertCreated()->json('data.id');
    $this->travel(9)->seconds();
    $this->getJson("{$this->base}/vpcs/{$vpc}/public-ips")->assertOk()->assertJsonCount(2, 'data')->assertJsonPath('data.0.nat', 'source')
        ->assertJsonPath('data.1.id', $ip)->assertJsonPath('data.1.status', 'ready')->assertJsonPath('data.1.vpc.name', 'prod');
    $provider = DB::table('public_ips')->where('id', $ip)->value('provider_ip_id');
    expect(DB::table('sim_public_ips')->where('id', $provider)->value('network_id'))->toBeNull();   // acquired on the VPC

    $this->postJson("{$this->base}/public-ips/{$ip}/firewall-rules", ['protocol' => 'tcp', 'start_port' => 22])->assertUnprocessable()->assertJsonValidationErrors(['protocol' => 'network ACL']);
    $this->postJson("{$this->base}/public-ips/{$ip}/port-forwarding-rules", ['protocol' => 'tcp', 'public_start' => 2222, 'private_start' => 22, 'virtual_machine_id' => $machine])->assertCreated();
    $this->travel(9)->seconds();
    $this->getJson("{$this->base}/public-ips/{$ip}")->assertJsonPath('data.port_forwarding_rules.0.status', 'active');
    expect(DB::table('sim_public_ips')->where('id', $provider)->value('network_id'))->toBe(DB::table('networks')->where('id', $web)->value('provider_network_id'));   // now the tier's
});

it('runs security groups: rules in and out, chosen for a machine on a security-group network, changed while stopped', function (): void {
    $mumbai = Region::query()->where('code', 'in-mum-1')->sole();
    $sharedNetwork = DB::table('sim_networks')->where('guest_type', 'Shared')->where('zone_id', $mumbai->provider_zone_id)->value('id');
    $sg = NetworkOffering::query()->create(['kind' => NetworkOffering::SHARED, 'code' => 'shared-sg', 'name' => 'Shared with security groups', 'services' => ['SecurityGroup', 'Dhcp'], 'egress_default_allow' => true, 'is_enabled' => true]);
    ProductOffering::query()->create(['product_type' => ProductOffering::NETWORK_TYPE, 'product_id' => $sg->id, 'region_id' => $mumbai->id, 'offering_id' => $sharedNetwork, 'details' => ['name' => 'Shared SG']]);

    $this->postJson("{$this->base}/security-groups", ['region_id' => $mumbai->id, 'name' => 'default'])->assertUnprocessable()->assertJsonValidationErrors('name');
    $web = $this->postJson("{$this->base}/security-groups", ['region_id' => $mumbai->id, 'name' => 'web', 'description' => 'HTTP in'])->assertCreated()->json('data.id');
    $this->postJson("{$this->base}/security-groups/{$web}/rules", ['direction' => 'ingress', 'protocol' => 'tcp', 'cidr' => '0.0.0.0/0'])->assertUnprocessable()->assertJsonValidationErrors('start_port');
    $this->postJson("{$this->base}/security-groups/{$web}/rules", ['direction' => 'ingress', 'protocol' => 'tcp', 'start_port' => 80, 'end_port' => 443, 'cidr' => '0.0.0.0/0'])->assertCreated()->assertJsonPath('data.status', 'adding');
    $out = $this->postJson("{$this->base}/security-groups/{$web}/rules", ['direction' => 'egress', 'protocol' => 'all', 'cidr' => '10.0.0.0/8'])->assertCreated()->json('data.id');
    $this->travel(9)->seconds();
    $group = $this->getJson("{$this->base}/security-groups/{$web}")->assertJsonPath('data.rules.0.status', 'active')->json('data');
    expect(DB::table('security_group_rules')->where('id', $group['rules'][0]['id'])->value('provider_rule_id'))->not->toBeNull();   // found after its job

    // A machine on the security-group network joins it when made; an isolated network has none.
    $this->postJson("{$this->base}/virtual-machines", order(['security_group_ids' => [$web]]))->assertUnprocessable()->assertJsonValidationErrors(['security_group_ids' => 'no security groups']);
    $machine = $this->postJson("{$this->base}/virtual-machines", order(['name' => 'sg-01', 'shared_network_type_id' => $sg->id, 'public_ipv4' => false, 'security_group_ids' => [$web]]))->assertCreated()->json('data.id');
    $this->travel(9)->seconds();
    $this->getJson("{$this->base}/virtual-machines/{$machine}")->assertJsonPath('data.status', 'running')->assertJsonPath('data.security_groups.0.name', 'web')->assertJsonPath('data.security_groups_enabled', true);
    expect(DB::table('sim_vm_security_groups')->where('virtual_machine_id', Machine::query()->findOrFail($machine)->provider_vm_id)->value('security_group_id'))->toBe(SecurityGroup::query()->findOrFail($web)->provider_group_id);
    $this->deleteJson("{$this->base}/security-groups/{$web}")->assertConflict();   // in use

    $this->putJson("{$this->base}/virtual-machines/{$machine}/security-groups", ['security_group_ids' => []])->assertConflict();   // running
    $this->postJson("{$this->base}/virtual-machines/{$machine}/stop")->assertOk();
    $this->travel(9)->seconds();
    $this->getJson("{$this->base}/virtual-machines/{$machine}")->assertJsonPath('data.status', 'stopped');
    $this->putJson("{$this->base}/virtual-machines/{$machine}/security-groups", ['security_group_ids' => []])->assertOk()->assertJsonPath('data.security_groups', []);
    $this->deleteJson("{$this->base}/security-group-rules/{$out}")->assertOk()->assertJsonPath('data.status', 'deleting');
    $this->travel(9)->seconds();
    $this->getJson("{$this->base}/security-groups/{$web}")->assertJsonCount(1, 'data.rules');
    $this->deleteJson("{$this->base}/security-groups/{$web}")->assertNoContent();
    $this->getJson("{$this->base}/security-groups")->assertJsonCount(0, 'data');
});

it('treats a network\'s source NAT address as a public IP of its own: rules yes, release and static NAT no', function (): void {
    $machine = runningMachine();
    $network = Machine::query()->findOrFail($machine)->network_id;
    $snat = collect($this->getJson("{$this->base}/public-ips")->assertOk()->json('data'))->firstWhere('nat', 'source');
    expect($snat['id'])->toMatch('/^[0-9a-f-]{36}$/')->and($snat['source_nat'])->toBeTrue()->and($snat['extra'])->toBeFalse()
        ->and($snat['address'])->toBe(Network::query()->findOrFail($network)->source_nat_ip);
    $this->getJson("{$this->base}/public-ips")->assertJsonCount(collect($this->getJson("{$this->base}/public-ips")->json('data'))->count(), 'data');   // listed once, again
    expect(DB::table('public_ips')->where('network_id', $network)->where('source_nat', true)->count())->toBe(1);
    $this->getJson("{$this->base}/public-ips/{$snat['id']}")->assertOk()->assertJsonPath('data.nat', 'source');

    $this->postJson("{$this->base}/public-ips/{$snat['id']}/port-forwarding-rules", ['protocol' => 'tcp', 'public_start' => 2222, 'private_start' => 22, 'virtual_machine_id' => $machine])->assertCreated();
    $this->deleteJson("{$this->base}/public-ips/{$snat['id']}")->assertConflict()->assertJsonPath('message', fn (string $m) => str_contains($m, 'outbound address'));
    $this->postJson("{$this->base}/public-ips/{$snat['id']}/static-nat", ['virtual_machine_id' => $machine])->assertUnprocessable();
});

it('adds and deletes an isolated network\'s egress rules, against its type\'s default', function (): void {
    $mumbai = Region::query()->where('code', 'in-mum-1')->value('id');
    $net = $this->postJson("{$this->base}/networks", ['name' => 'out', 'region_id' => $mumbai, 'offering_id' => standardOffering(), 'cidr' => '10.70.0.0/24'])->assertCreated()->json('data.id');
    $this->getJson("{$this->base}/networks/{$net}/egress-rules")->assertOk()->assertJsonCount(0, 'data')->assertJsonPath('meta.default_allow', true);
    $this->postJson("{$this->base}/networks/{$net}/egress-rules", ['protocol' => 'tcp'])->assertUnprocessable()->assertJsonValidationErrors('start_port');
    $rule = $this->postJson("{$this->base}/networks/{$net}/egress-rules", ['protocol' => 'tcp', 'start_port' => 25, 'dest_cidrs' => ['0.0.0.0/0']])->assertCreated()
        ->assertJsonPath('data.status', 'adding')->assertJsonPath('data.cidrs', ['10.70.0.0/24'])->json('data.id');   // from the whole network by default
    $this->postJson("{$this->base}/networks/{$net}/egress-rules", ['protocol' => 'tcp', 'start_port' => 25, 'dest_cidrs' => ['0.0.0.0/0']])->assertUnprocessable()->assertJsonValidationErrors(['start_port' => 'already there']);
    $this->postJson("{$this->base}/networks/{$net}/egress-rules", ['protocol' => 'all'])->assertCreated();
    $this->travel(9)->seconds();
    $this->getJson("{$this->base}/networks/{$net}/egress-rules")->assertJsonCount(2, 'data')->assertJsonPath('data.0.status', 'active');
    $this->deleteJson("{$this->base}/egress-rules/{$rule}")->assertOk()->assertJsonPath('data.status', 'deleting');
    $this->travel(9)->seconds();
    $this->getJson("{$this->base}/networks/{$net}/egress-rules")->assertJsonCount(1, 'data')->assertJsonPath('data.0.protocol', 'all');
});

it('renames and restarts a network and a VPC in the cloud', function (): void {
    $mumbai = Region::query()->where('code', 'in-mum-1')->value('id');
    $net = $this->postJson("{$this->base}/networks", ['name' => 'backend', 'region_id' => $mumbai, 'offering_id' => standardOffering(), 'cidr' => '10.60.0.0/24'])->assertCreated()->json('data.id');
    $this->postJson("{$this->base}/networks", ['name' => 'other', 'region_id' => $mumbai, 'offering_id' => standardOffering(), 'cidr' => '10.61.0.0/24'])->assertCreated();
    $this->patchJson("{$this->base}/networks/{$net}", ['name' => 'other'])->assertUnprocessable()->assertJsonValidationErrors(['name' => 'already has']);
    $this->patchJson("{$this->base}/networks/{$net}", ['name' => 'backend-eu', 'description' => 'App servers'])->assertOk()
        ->assertJsonPath('data.name', 'backend-eu')->assertJsonPath('data.description', 'App servers')->assertJsonPath('data.busy', true);
    $this->postJson("{$this->base}/networks/{$net}/restart")->assertConflict();   // busy
    $this->travel(9)->seconds();
    $this->getJson("{$this->base}/networks/{$net}")->assertJsonPath('data.busy', false);
    expect(DB::table('sim_networks')->where('id', Network::query()->findOrFail($net)->provider_network_id)->value('name'))->toBe('backend-eu');
    $this->postJson("{$this->base}/networks/{$net}/restart", ['cleanup' => true])->assertOk()->assertJsonPath('data.busy', true);
    $this->travel(9)->seconds();
    $this->getJson("{$this->base}/networks/{$net}")->assertJsonPath('data.busy', false)->assertJsonPath('data.failure_message', null);

    $type = NetworkOffering::query()->create(['kind' => NetworkOffering::VPC, 'code' => 'vpc-standard', 'name' => 'Standard VPC', 'services' => [], 'egress_default_allow' => true, 'is_enabled' => true,
        'cloudbill_offering' => 'cloud.network.type.vpc-standard', 'cloudbill_charge_type' => 'usage', 'cloudbill_meter' => 'network.vpc.hours', 'price_unit' => 'hour']);
    ProductOffering::query()->create(['product_type' => ProductOffering::NETWORK_TYPE, 'product_id' => $type->id, 'region_id' => $mumbai, 'offering_id' => 'vpc-default', 'details' => ['name' => 'Default VPC offering']]);
    $this->rates['cloud.network.type.vpc-standard|'] = '1.20';
    $vpc = $this->postJson("{$this->base}/vpcs", ['name' => 'prod', 'region_id' => $mumbai, 'type_id' => $type->id])->assertCreated()->json('data.id');
    $this->travel(9)->seconds();
    $this->getJson("{$this->base}/vpcs/{$vpc}")->assertJsonPath('data.status', 'ready');
    $this->patchJson("{$this->base}/vpcs/{$vpc}", ['name' => 'prod-eu', 'description' => 'Production'])->assertOk()->assertJsonPath('data.description', 'Production');
    $this->travel(9)->seconds();
    $this->getJson("{$this->base}/vpcs/{$vpc}")->assertJsonPath('data.busy', false);
    expect(DB::table('sim_vpcs')->where('id', Vpc::query()->findOrFail($vpc)->provider_vpc_id)->value('name'))->toBe('prod-eu');
    $this->postJson("{$this->base}/vpcs/{$vpc}/restart")->assertOk()->assertJsonPath('data.busy', true);
    $this->travel(9)->seconds();
    $this->getJson("{$this->base}/vpcs/{$vpc}")->assertJsonPath('data.busy', false);
});

it('creates a VPC billed once ready, adds tiers inside it, runs machines in a tier, and deletes it only without tiers', function (): void {
    $mumbai = Region::query()->where('code', 'in-mum-1')->value('id');
    $type = NetworkOffering::query()->create(['kind' => NetworkOffering::VPC, 'code' => 'vpc-standard', 'name' => 'Standard VPC', 'services' => [], 'egress_default_allow' => true, 'is_enabled' => true,
        'cloudbill_offering' => 'cloud.network.type.vpc-standard', 'cloudbill_charge_type' => 'usage', 'cloudbill_meter' => 'network.vpc.hours', 'price_unit' => 'hour']);
    ProductOffering::query()->create(['product_type' => ProductOffering::NETWORK_TYPE, 'product_id' => $type->id, 'region_id' => $mumbai, 'offering_id' => 'vpc-default', 'details' => ['name' => 'Default VPC offering']]);
    $this->rates['cloud.network.type.vpc-standard|'] = '1.20';
    $tierOffering = DB::table('sim_network_offerings')->where('code', 'isolated-standard')->value('id');

    $this->postJson("{$this->base}/vpcs", ['name' => 'prod', 'region_id' => $mumbai, 'type_id' => standardOffering()])->assertUnprocessable()->assertJsonValidationErrors('type_id');   // not a VPC type
    $vpc = $this->postJson("{$this->base}/vpcs", ['name' => 'prod', 'region_id' => $mumbai, 'type_id' => $type->id])->assertCreated()
        ->assertJsonPath('data.status', 'creating')->assertJsonPath('data.cidr', '10.10.0.0/16')->json('data.id');
    $this->postJson("{$this->base}/vpcs/{$vpc}/tiers", ['name' => 'web'])->assertStatus(409);   // not ready yet
    $this->travel(9)->seconds();
    $this->getJson("{$this->base}/vpcs/{$vpc}")->assertJsonPath('data.status', 'ready')->assertJsonPath('data.source_nat_ip', fn ($ip) => is_string($ip));
    $registered = collect($this->sent)->first(fn (Request $r) => str_ends_with($r->url(), '/resources') && $r['external_resource_type'] === 'network.vpc');
    expect($registered['offering_reference'])->toBe('cloud.network.type.vpc-standard')->and($registered['external_resource_id'])->toBe($vpc);

    // Tiers need the region's tier offering (staff set it in the region's VPCs service).
    $this->postJson("{$this->base}/vpcs/{$vpc}/tiers", ['name' => 'web'])->assertStatus(409)->assertJsonPath('message', fn (string $m) => str_contains($m, 'not available in this region'));
    DB::table('region_services')->insert(['id' => (string) Str::uuid7(), 'region_id' => $mumbai, 'service_key' => 'vpc', 'settings' => json_encode(['tier_network_offering' => $tierOffering]),
        'created_at' => now(), 'updated_at' => now()]);
    $web = $this->postJson("{$this->base}/vpcs/{$vpc}/tiers", ['name' => 'web'])->assertCreated()->assertJsonPath('data.cidr', '10.10.1.0/24')->assertJsonPath('data.billed', false)->json('data.id');
    $this->postJson("{$this->base}/vpcs/{$vpc}/tiers", ['name' => 'db', 'cidr' => '10.20.0.0/24'])->assertUnprocessable()->assertJsonValidationErrors(['cidr' => 'inside the VPC']);
    $this->postJson("{$this->base}/vpcs/{$vpc}/tiers", ['name' => 'db', 'cidr' => '10.10.1.128/25'])->assertUnprocessable()->assertJsonValidationErrors(['cidr' => 'overlaps']);

    // A machine in the tier; the free tier is never billed, the VPC carries the price.
    $machine = $this->postJson("{$this->base}/virtual-machines", order(['public_ipv4' => false, 'network_id' => $web]))->assertCreated()->json('data.id');
    $this->travel(9)->seconds();
    $this->getJson("{$this->base}/virtual-machines/{$machine}")->assertJsonPath('data.status', 'running');
    expect(collect($this->sent)->filter(fn (Request $r) => str_ends_with($r->url(), '/resources') && in_array($r['external_resource_type'], ['network.network', 'network.vpc_tier'], true))->count())->toBe(0);
    $this->getJson("{$this->base}/networks/{$web}")->assertJsonPath('data.vpc.name', 'prod');
    $this->postJson("{$this->base}/networks/{$web}/billing", ['billing_cycle' => 'monthly'])->assertStatus(409);

    $this->deleteJson("{$this->base}/vpcs/{$vpc}")->assertStatus(409)->assertJsonPath('message', fn (string $m) => str_contains($m, 'still has 1 tier'));
    $this->deleteJson("{$this->base}/virtual-machines/{$machine}", ['confirm_name' => 'web-prod-01'])->assertOk();
    $this->travel(9)->seconds();
    $this->getJson("{$this->base}/virtual-machines/{$machine}");
    $this->deleteJson("{$this->base}/networks/{$web}")->assertOk();
    $this->travel(9)->seconds();
    $this->getJson("{$this->base}/networks/{$web}")->assertJsonPath('data.status', 'deleted');
    $list = $this->postJson("{$this->base}/vpcs/{$vpc}/acl-lists", ['name' => 'left-over'])->assertCreated()->json('data.id');
    $this->travel(9)->seconds();
    $this->artisan('platform:networks:sync')->assertSuccessful();
    $this->deleteJson("{$this->base}/vpcs/{$vpc}")->assertOk()->assertJsonPath('data.status', 'deleting');
    $this->travel(9)->seconds();
    $this->artisan('platform:networks:sync')->assertSuccessful();
    $this->getJson("{$this->base}/vpcs/{$vpc}")->assertJsonPath('data.status', 'deleted');
    expect(DB::table('network_acl_lists')->where('id', $list)->value('status'))->toBe('deleted');   // the cloud deletes a VPC's lists with it
    $ended = collect($this->sent)->last(fn (Request $r) => str_ends_with($r->url(), '/resource-events') && $r['external_resource_type'] === 'network.vpc');
    expect($ended['type'])->toBe('terminated')->and($ended['external_resource_id'])->toBe($vpc);
});

it('makes networks of a free type without billing them, for a machine\'s default network too', function (): void {
    NetworkOffering::query()->whereKey(standardOffering())->update(['is_free' => true]);   // staff: networks are free
    unset($this->rates['cloud.network.type.isolated-standard|'], $this->rates['cloud.network.type.isolated-standard|monthly'], $this->rates['cloud.network.type.isolated-standard|annual']);
    $mumbai = Region::query()->where('code', 'in-mum-1')->value('id');
    $type = collect($this->getJson("{$this->base}/catalog")->json('data.network_offerings'))->firstWhere('id', standardOffering());
    expect($type['free'])->toBeTrue()->and(array_filter($type['prices']))->toBe([]);

    // A machine on monthly billing: its default network is made free (hourly in name), and the order doesn't price it.
    $id = $this->postJson("{$this->base}/virtual-machines", order(['public_ipv4' => false, 'billing_cycle' => 'monthly']))->assertCreated()->json('data.id');
    $this->travel(9)->seconds();
    $network = $this->getJson("{$this->base}/virtual-machines/{$id}")->assertJsonPath('data.status', 'running')->json('data.network');
    $shown = $this->getJson("{$this->base}/networks/{$network['id']}")->assertJsonPath('data.status', 'implemented')->assertJsonPath('data.free', true)->json('data');
    expect($shown['price'])->toBeNull()->and(Network::query()->find($network['id']))->price_reference->toBeNull()->billing_cycle->toBe('hourly');
    $this->artisan('platform:networks:sync')->assertSuccessful();
    expect(collect($this->sent)->contains(fn (Request $r) => str_ends_with($r->url(), '/resources') && $r['external_resource_type'] === 'network.network'))->toBeFalse();   // never billed
    $this->postJson("{$this->base}/networks/{$network['id']}/billing", ['billing_cycle' => 'monthly'])->assertConflict();

    // One of its own: free too.
    $this->postJson("{$this->base}/networks", ['name' => 'backend', 'region_id' => $mumbai, 'offering_id' => standardOffering(), 'cidr' => '10.30.0.0/24', 'billing_cycle' => 'annual'])
        ->assertCreated()->assertJsonPath('data.free', true)->assertJsonPath('data.billing_cycle', 'hourly');
});

it('creates networks with a private range of their own, and bills one only once a machine implements it', function (): void {
    $mumbai = Region::query()->where('code', 'in-mum-1')->value('id');
    $this->postJson("{$this->base}/networks/estimate", ['offering_id' => standardOffering(), 'region_id' => $mumbai])->assertOk()
        ->assertJsonPath('data.total.amount', '584.00')->assertJsonPath('data.suggested_cidr', '10.1.1.0/24');

    $network = $this->postJson("{$this->base}/networks", ['name' => 'backend-prod', 'region_id' => $mumbai, 'offering_id' => standardOffering(), 'cidr' => '10.20.0.0/22'])
        ->assertCreated()->assertJsonPath('data.status', 'creating')->assertJsonPath('data.gateway', '10.20.0.1')->assertJsonPath('data.source_nat_ip', null)->json('data');
    $this->getJson("{$this->base}/networks/{$network['id']}")->assertJsonPath('data.status', 'allocated');   // made in the cloud right after the response
    // A network type without a network offering in the region (docs/ADMIN_PLAN.md S3e) is refused there.
    $pune = Region::query()->where('code', 'in-pnq-1')->value('id');
    ProductOffering::query()->where('product_type', ProductOffering::NETWORK_TYPE)->where('product_id', standardOffering())->where('region_id', $pune)->delete();
    $this->postJson("{$this->base}/networks", ['name' => 'pnq', 'region_id' => $pune, 'offering_id' => standardOffering()])->assertUnprocessable()->assertJsonValidationErrors(['offering_id' => 'not offered in Pune 1']);
    $this->postJson("{$this->base}/networks", ['name' => 'other', 'region_id' => $mumbai, 'offering_id' => standardOffering(), 'cidr' => '10.20.2.0/24'])
        ->assertUnprocessable()->assertJsonValidationErrors(['cidr' => 'overlaps backend-prod']);
    foreach (['8.8.8.0/24', '10.0.0.0/8', '10.1.1.0/29', 'banana'] as $bad) {
        $this->postJson("{$this->base}/networks", ['name' => 'bad', 'region_id' => $mumbai, 'offering_id' => standardOffering(), 'cidr' => $bad])->assertUnprocessable()->assertJsonValidationErrors('cidr');
    }
    $this->postJson("{$this->base}/networks", ['name' => 'backend-prod', 'region_id' => $mumbai, 'offering_id' => standardOffering()])->assertUnprocessable()->assertJsonValidationErrors(['name' => 'already has']);
    expect(collect($this->sent)->contains(fn (Request $r) => str_ends_with($r->url(), '/resources')))->toBeFalse();   // nothing running: not billed

    $machine = $this->postJson("{$this->base}/virtual-machines", order(['network_id' => $network['id'], 'public_ipv4' => false]))->assertCreated()->json('data');
    $this->travel(9)->seconds();
    $shown = $this->getJson("{$this->base}/virtual-machines/{$machine['id']}")->assertJsonPath('data.status', 'running')->assertJsonPath('data.network.name', 'backend-prod')->json('data');
    expect($shown['private_ip'])->toBe('10.20.0.2');   // first free address after the router's gateway
    $implemented = $this->getJson("{$this->base}/networks/{$network['id']}")->assertJsonPath('data.status', 'implemented')->assertJsonPath('data.machine_count', 1)->json('data');
    expect($implemented['source_nat_ip'])->toStartWith('103.21.58.')->and($implemented['machines'])->toHaveCount(1);
    $billed = collect($this->sent)->filter(fn (Request $r) => str_ends_with($r->url(), '/resources') && $r['external_resource_type'] === 'network.network');
    expect($billed)->toHaveCount(1)->and($billed->first()['offering_reference'])->toBe('cloud.network.type.isolated-standard')->and($billed->first()['external_resource_id'])->toBe($network['id']);

    // A second machine on it: same network, the next address, no second network charge.
    $second = $this->postJson("{$this->base}/virtual-machines", order(['name' => 'web-02', 'network_id' => $network['id'], 'public_ipv4' => false]))->json('data.id');
    $this->travel(9)->seconds();
    expect($this->getJson("{$this->base}/virtual-machines/{$second}")->json('data.private_ip'))->toBe('10.20.0.3')
        ->and(collect($this->sent)->filter(fn (Request $r) => str_ends_with($r->url(), '/resources') && $r['external_resource_type'] === 'network.network'))->toHaveCount(1);
});

it('puts a first machine on the region\'s default network, made for it and reused after', function (): void {
    $first = $this->postJson("{$this->base}/virtual-machines", order(['public_ipv4' => false]))->assertCreated()->json('data');
    expect($first['network']['name'])->toBe('default-in-mum-1')->and($first['network']['cidr'])->toBe('10.1.1.0/24');
    $this->postJson("{$this->base}/virtual-machines", order(['name' => 'web-02', 'public_ipv4' => false]))->assertCreated()->assertJsonPath('data.network.id', $first['network']['id']);
    $this->getJson("{$this->base}/networks")->assertJsonCount(1, 'data')->assertJsonPath('limits.networks', 1)->assertJsonPath('limits.max_networks', 5);
});

it('deletes a network only once it has no machines, ending its billing', function (): void {
    $machine = $this->postJson("{$this->base}/virtual-machines", order(['public_ipv4' => false]))->json('data');
    $network = $machine['network']['id'];
    $this->travel(9)->seconds();
    $this->getJson("{$this->base}/virtual-machines/{$machine['id']}")->assertJsonPath('data.status', 'running');

    $this->deleteJson("{$this->base}/networks/{$network}")->assertStatus(409)->assertJsonPath('message', 'The network still has 1 machine. Destroy them first.');
    $this->deleteJson("{$this->base}/virtual-machines/{$machine['id']}", ['confirm_name' => 'web-prod-01'])->assertOk();
    $this->travel(9)->seconds();
    $this->getJson("{$this->base}/virtual-machines/{$machine['id']}")->assertJsonPath('data.status', 'destroyed');

    $this->deleteJson("{$this->base}/networks/{$network}")->assertOk()->assertJsonPath('data.status', 'deleting');
    $this->travel(9)->seconds();
    $this->getJson("{$this->base}/networks/{$network}")->assertJsonPath('data.status', 'deleted')->assertJsonPath('data.source_nat_ip', null);
    $terminated = collect($this->sent)->first(fn (Request $r) => str_ends_with($r->url(), '/resource-events') && $r['external_resource_id'] === $network);
    expect($terminated['type'])->toBe('terminated')->and($terminated['external_resource_type'])->toBe('network.network');

    limits(['network.networks' => 1]);
    $mumbai = Region::query()->where('code', 'in-mum-1')->value('id');
    $this->postJson("{$this->base}/networks", ['name' => 'a', 'region_id' => $mumbai, 'offering_id' => standardOffering()])->assertCreated();
    $this->postJson("{$this->base}/networks", ['name' => 'b', 'region_id' => $mumbai, 'offering_id' => standardOffering()])->assertUnprocessable()->assertJsonValidationErrors(['name' => "2 of your organization's 1 networks"]);
});

it('answers a malformed id filter with a validation error, not a server error', function (): void {
    $this->getJson("{$this->base}/volumes?virtual_machine_id=01a22e2f")->assertUnprocessable()->assertJsonValidationErrors('virtual_machine_id');
    $this->getJson("{$this->base}/networks?region_id=nope")->assertUnprocessable()->assertJsonValidationErrors('region_id');
    $this->getJson("{$this->base}/virtual-machines/01a22e2f")->assertNotFound();
});

it('pages resource lists with a status filter and counts for every filter', function (): void {
    foreach (['web-01', 'web-02', 'web-03'] as $name) {
        $this->postJson("{$this->base}/virtual-machines", order(['name' => $name, 'public_ipv4' => false]))->assertCreated();
    }
    $this->travel(9)->seconds();
    $first = $this->getJson("{$this->base}/virtual-machines?per_page=2")->assertOk()->json();
    expect($first['data'])->toHaveCount(2)->and($first['meta'])->toMatchArray(['page' => 1, 'per_page' => 2, 'total' => 3, 'last_page' => 2, 'status' => 'all'])
        ->and($first['meta']['counts'])->toMatchArray(['all' => 3, 'live' => 3, 'running' => 3, 'stopped' => 0, 'gone' => 0])
        ->and(array_column($first['data'], 'name'))->toBe(['web-03', 'web-02']);   // newest first
    $this->getJson("{$this->base}/virtual-machines?per_page=2&page=2")->assertJsonCount(1, 'data')->assertJsonPath('data.0.name', 'web-01');
    $this->getJson("{$this->base}/virtual-machines?status=stopped")->assertJsonCount(0, 'data')->assertJsonPath('limits.machines', 3);
    $this->getJson("{$this->base}/virtual-machines")->assertJsonPath('meta.per_page', 10);   // the portal's default
    $this->getJson("{$this->base}/virtual-machines?status=nope")->assertUnprocessable()->assertJsonValidationErrors('status');
    $this->getJson("{$this->base}/virtual-machines?per_page=500")->assertUnprocessable();
    $this->getJson("{$this->base}/networks?status=active")->assertOk()->assertJsonPath('meta.counts.active', 1);
    $this->getJson("{$this->base}/volumes")->assertOk()->assertJsonPath('meta.counts.all', 0);
});

it('sells CPU and memory apart from disks: a boot disk of the customer\'s size and volumes ordered with the machine', function (): void {
    Size::query()->where('code', 'c2-4')->update(['cloudbill_offering' => 'cloud.compute.plan.c2-4', 'cloudbill_charge_type' => 'usage', 'cloudbill_meter' => 'compute.instance.hours',
        'price_unit' => 'hour', 'is_enabled' => true]);
    $this->rates['cloud.compute.plan.c2-4|'] = '2.56';
    $basic = Size::query()->where('code', 'c2-4')->value('id');

    // The boot disk is required for such a size, within the image's and the platform's minimum (20 GB).
    $this->postJson("{$this->base}/virtual-machines", order(['size_id' => $basic]))->assertUnprocessable()->assertJsonValidationErrors(['boot_disk_gb' => 'from 20 to 2000 GB']);
    $this->postJson("{$this->base}/virtual-machines", order(['size_id' => $basic, 'boot_disk_gb' => 15]))->assertUnprocessable()->assertJsonValidationErrors('boot_disk_gb');
    $this->postJson("{$this->base}/virtual-machines", order(['size_id' => $basic, 'boot_disk_gb' => 40, 'volumes' => [10, 10, 10, 10, 10]]))->assertUnprocessable()->assertJsonValidationErrors('volumes');

    // CloudBill's month: 2.56 + 40 GB × 0.011 + 20 GB × 0.011 per hour (no IPv4), and the new default network's 0.80.
    $this->postJson("{$this->base}/virtual-machines/estimate", ['size_id' => $basic, 'public_ipv4' => false, 'boot_disk_gb' => 40, 'volumes' => [20],
        'region_id' => Region::query()->where('code', 'in-mum-1')->value('id')])->assertOk()->assertJsonPath('data.total.amount', bcmul(bcadd(bcadd('2.56', '0.66', 2), '0.80', 2), '730', 2));

    $machine = $this->postJson("{$this->base}/virtual-machines", order(['size_id' => $basic, 'boot_disk_gb' => 40, 'volumes' => [20], 'public_ipv4' => false]))
        ->assertCreated()->assertJsonPath('data.boot_disk_gb', 40)->assertJsonPath('data.boot_disk_separate', true)->json('data');
    $this->assertDatabaseCount('volumes', 0);   // nothing exists, or is billed, before the machine runs
    $this->travel(9)->seconds();
    $this->getJson("{$this->base}/virtual-machines/{$machine['id']}")->assertJsonPath('data.status', 'running');

    $volumes = collect($this->getJson("{$this->base}/volumes?virtual_machine_id={$machine['id']}")->json('data'))->keyBy('kind');
    expect($volumes['boot'])->toMatchArray(['name' => 'web-prod-01-boot', 'size_gb' => 40, 'status' => 'attached', 'device' => '/dev/vda'])
        ->and($volumes['data'])->toMatchArray(['name' => 'web-prod-01-data-1', 'size_gb' => 20]);
    $this->travel(9)->seconds();   // created…
    $this->getJson("{$this->base}/volumes/{$volumes['data']['id']}")->assertJsonPath('data.status', 'attaching');
    $this->travel(9)->seconds();   // …then attached
    $this->getJson("{$this->base}/volumes/{$volumes['data']['id']}")->assertJsonPath('data.status', 'attached')->assertJsonPath('data.device', '/dev/vdb');
    $registered = collect($this->sent)->filter(fn (Request $r) => str_ends_with($r->url(), '/resources') && $r['external_resource_type'] === 'storage.volume');
    expect($registered->pluck('quantity')->sort()->values()->all())->toBe(['20', '40'])
        ->and($registered->firstWhere('external_resource_id', $volumes['boot']['id'])['offering_reference'])->toBe('cloud.storage.class.block_storage_ssd');

    // The boot disk stays with its machine…
    $this->postJson("{$this->base}/volumes/{$volumes['boot']['id']}/detach")->assertConflict();
    $this->deleteJson("{$this->base}/volumes/{$volumes['boot']['id']}")->assertConflict();
    // …and goes with it; the data volume stays, detached.
    $this->deleteJson("{$this->base}/virtual-machines/{$machine['id']}", ['confirm_name' => 'web-prod-01'])->assertOk();
    $this->travel(9)->seconds();
    $this->getJson("{$this->base}/virtual-machines/{$machine['id']}")->assertJsonPath('data.status', 'destroyed');
    $this->getJson("{$this->base}/volumes/{$volumes['boot']['id']}")->assertJsonPath('data.status', 'deleted');
    $this->getJson("{$this->base}/volumes/{$volumes['data']['id']}")->assertJsonPath('data.status', 'available');
    $ended = collect($this->sent)->first(fn (Request $r) => str_ends_with($r->url(), '/resource-events') && $r['external_resource_id'] === $volumes['boot']['id']);
    expect($ended['type'])->toBe('terminated');
});

it('counts boot disks and ordered volumes in the storage limit', function (): void {
    Size::query()->where('code', 'c2-4')->update(['cloudbill_offering' => 'cloud.compute.plan.c2-4', 'cloudbill_charge_type' => 'usage', 'cloudbill_meter' => 'compute.instance.hours',
        'price_unit' => 'hour', 'is_enabled' => true]);
    $this->rates['cloud.compute.plan.c2-4|'] = '2.56';
    limits(['storage.disk_gb' => 100]);
    $this->postJson("{$this->base}/virtual-machines", order(['size_id' => Size::query()->where('code', 'c2-4')->value('id'), 'boot_disk_gb' => 80, 'volumes' => [30]]))
        ->assertUnprocessable()->assertJsonValidationErrors(['boot_disk_gb' => "110 of your organization's 100 GB"]);
});

/** Sizes without a disk (D1), priced in the fake CloudBill. */
function diskSeparateSizes(object $test): void
{
    foreach (['c1-2' => ['starter', '1.06'], 'c2-4' => ['basic', '2.56'], 'c4-8' => ['standard', '5.12']] as $code => [$name, $rate]) {
        Size::query()->where('code', $code)->update(['cloudbill_offering' => "compute.std.{$name}", 'cloudbill_charge_type' => 'usage', 'cloudbill_meter' => 'compute.instance.hours',
            'price_unit' => 'hour', 'is_enabled' => true]);
        $test->rates = [...$test->rates, "cloud.compute.plan.{$code}|" => $rate];
    }
}

it('grows a boot disk and a data volume, never shrinks them, and tells CloudBill the new size', function (): void {
    diskSeparateSizes($this);
    $machine = $this->postJson("{$this->base}/virtual-machines", order(['size_id' => Size::query()->where('code', 'c1-2')->value('id'), 'boot_disk_gb' => 40, 'public_ipv4' => false]))->json('data');
    $this->travel(9)->seconds();
    $this->getJson("{$this->base}/virtual-machines/{$machine['id']}")->assertJsonPath('data.status', 'running');
    $boot = collect($this->getJson("{$this->base}/volumes?virtual_machine_id={$machine['id']}")->json('data'))->firstWhere('kind', 'boot');

    $this->postJson("{$this->base}/volumes/{$boot['id']}/resize", ['size_gb' => 30])->assertUnprocessable()->assertJsonValidationErrors(['size_gb' => 'never shrink']);
    $this->postJson("{$this->base}/volumes/{$boot['id']}/resize", ['size_gb' => 100])->assertOk()->assertJsonPath('data.status', 'resizing')->assertJsonPath('data.busy', true);
    $this->postJson("{$this->base}/volumes/{$boot['id']}/resize", ['size_gb' => 120])->assertConflict();   // one change at a time
    $this->travel(9)->seconds();
    $this->getJson("{$this->base}/volumes/{$boot['id']}")->assertJsonPath('data.status', 'attached')->assertJsonPath('data.size_gb', 100);
    $resized = collect($this->sent)->first(fn (Request $r) => str_ends_with($r->url(), '/resource-events') && $r['external_resource_id'] === $boot['id'] && $r['type'] === 'updated');
    expect($resized['changes'])->toBe(['quantity' => '100'])->and($resized['event_id'])->toBe("resized:storage.volume:{$boot['id']}:100");
    $this->getJson("{$this->base}/virtual-machines/{$machine['id']}")->assertJsonPath('data.boot_disk_gb', 100);   // the machine shows its grown disk

    limits(['storage.disk_gb' => 150]);
    $this->postJson("{$this->base}/volumes/{$boot['id']}/resize", ['size_gb' => 200])->assertUnprocessable()->assertJsonValidationErrors(['size_gb' => "200 of your organization's 150 GB"]);
});

it('resizes a stopped machine up or down, its disks untouched, and moves it to the new size in CloudBill', function (): void {
    diskSeparateSizes($this);
    $machine = $this->postJson("{$this->base}/virtual-machines", order(['size_id' => Size::query()->where('code', 'c2-4')->value('id'), 'boot_disk_gb' => 40, 'public_ipv4' => false]))->json('data');
    $this->travel(9)->seconds();
    $this->getJson("{$this->base}/virtual-machines/{$machine['id']}")->assertJsonPath('data.status', 'running');
    $small = Size::query()->where('code', 'c1-2')->value('id');
    $this->postJson("{$this->base}/virtual-machines/{$machine['id']}/resize", ['size_id' => $small])->assertConflict()->assertJsonPath('message', 'Stop the machine first: its size changes while it is stopped.');

    $this->postJson("{$this->base}/virtual-machines/{$machine['id']}/stop")->assertOk();
    $this->travel(9)->seconds();
    $this->postJson("{$this->base}/virtual-machines/{$machine['id']}/resize", ['size_id' => Size::query()->where('code', 'starter')->value('id')])->assertUnprocessable();   // an old size with a disk
    $this->postJson("{$this->base}/virtual-machines/{$machine['id']}/resize", ['size_id' => $small])->assertOk()->assertJsonPath('data.status', 'resizing');
    $this->travel(9)->seconds();
    $this->getJson("{$this->base}/virtual-machines/{$machine['id']}")->assertJsonPath('data.status', 'stopped')->assertJsonPath('data.size.code', 'c1-2')->assertJsonPath('data.boot_disk_gb', 40);
    $moved = collect($this->sent)->first(fn (Request $r) => str_ends_with($r->url(), '/resource-events') && $r['external_resource_id'] === $machine['id'] && $r['type'] === 'updated');
    expect($moved['changes'])->toBe(['offering_reference' => 'cloud.compute.plan.c1-2'])->and($moved['external_resource_type'])->toBe('compute.instance');

    // Up again, within the vCPU limit only.
    limits(['compute.vcpus' => 3]);
    $this->postJson("{$this->base}/virtual-machines/{$machine['id']}/resize", ['size_id' => Size::query()->where('code', 'c4-8')->value('id')])
        ->assertUnprocessable()->assertJsonValidationErrors(['size_id' => "4 of your organization's 3 vCPUs"]);
});

it('keeps machines whose size includes the disk on that size', function (): void {
    $machine = $this->postJson("{$this->base}/virtual-machines", order(['public_ipv4' => false]))->json('data');
    $this->travel(9)->seconds();
    $this->postJson("{$this->base}/virtual-machines/{$machine['id']}/stop");
    $this->travel(9)->seconds();
    $this->postJson("{$this->base}/virtual-machines/{$machine['id']}/resize", ['size_id' => Size::query()->where('code', 'standard')->value('id')])
        ->assertConflict()->assertJsonPath('message', fn (string $m) => str_contains($m, 'keeps that size'));
});

it('groups resources in projects: a default one, the current one for new resources, names and networks per project', function (): void {
    $projects = $this->getJson("{$this->base}/projects")->assertOk()->json();
    expect($projects['data'])->toHaveCount(1)->and($projects['data'][0])->toMatchArray(['name' => 'Default', 'is_default' => true]);
    $default = $projects['data'][0]['id'];

    $shop = $this->postJson("{$this->base}/projects", ['name' => 'Shop', 'icon' => 'shopping-cart', 'color' => 'violet'])->assertCreated()->json('data');
    $this->postJson("{$this->base}/projects", ['name' => 'shop'])->assertUnprocessable()->assertJsonValidationErrors(['name' => 'already have a project']);
    $this->postJson("{$this->base}/projects", ['name' => 'X', 'icon' => 'skull'])->assertUnprocessable()->assertJsonValidationErrors('icon');
    $this->patchJson("{$this->base}/projects/{$shop['id']}", ['description' => 'The web shop', 'purpose' => 'production'])->assertOk()
        ->assertJsonPath('data.description', 'The web shop')->assertJsonPath('data.purpose', 'production');
    $this->patchJson("{$this->base}/projects/{$shop['id']}", ['purpose' => 'fun'])->assertUnprocessable()->assertJsonValidationErrors('purpose');

    // Working in Shop: a new machine goes there, with Shop's own default network.
    $this->putJson("{$this->base}/current-project", ['project_id' => $shop['id']])->assertOk();
    $inShop = $this->postJson("{$this->base}/virtual-machines", order(['public_ipv4' => false]))->assertCreated()->assertJsonPath('data.project.name', 'Shop')->json('data');
    // The same name in another project is fine; and a machine can't use another project's network.
    $inDefault = $this->postJson("{$this->base}/virtual-machines", order(['public_ipv4' => false, 'project_id' => $default]))->assertCreated()->json('data');
    expect($inDefault['network']['id'])->not->toBe($inShop['network']['id'])->and($inDefault['network']['name'])->toBe($inShop['network']['name']);
    $this->postJson("{$this->base}/virtual-machines", order(['name' => 'web-02', 'public_ipv4' => false, 'project_id' => $default, 'network_id' => $inShop['network']['id']]))
        ->assertUnprocessable()->assertJsonValidationErrors(['network_id' => "this project's networks"]);

    $this->getJson("{$this->base}/virtual-machines?project_id={$shop['id']}")->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $inShop['id']);
    $this->getJson("{$this->base}/virtual-machines")->assertJsonCount(2, 'data');   // all projects
    $this->getJson("{$this->base}/projects/{$shop['id']}")->assertJsonPath('data.resources', ['machines' => 1, 'volumes' => 0, 'networks' => 1]);

    // A project with resources, or the default one, stays.
    $this->deleteJson("{$this->base}/projects/{$shop['id']}")->assertConflict()->assertJsonPath('message', 'The project still has 2 resources. Destroy or delete them first.');
    $this->deleteJson("{$this->base}/projects/{$default}")->assertConflict();
    $empty = $this->postJson("{$this->base}/projects", ['name' => 'Scratch'])->json('data.id');
    $this->deleteJson("{$this->base}/projects/{$empty}")->assertNoContent();

    // CloudBill learns the project of what it bills.
    $this->travel(9)->seconds();
    $this->getJson("{$this->base}/virtual-machines/{$inShop['id']}");
    $registered = collect($this->sent)->first(fn (Request $r) => str_ends_with($r->url(), '/resources') && $r['external_resource_id'] === $inShop['id']);
    expect($registered['metadata'])->toMatchArray(['project_id' => $shop['id'], 'project' => 'Shop']);
});

it('keeps projects to the organization and their changes to the right roles', function (): void {
    $member = User::factory()->create()->fresh();
    Member::query()->create(['organization_id' => $this->org, 'user_id' => $member->id, 'role' => 'billing']);
    $this->actingAs($member)->postJson("{$this->base}/projects", ['name' => 'Nope'])->assertForbidden();
    $this->actingAs($member)->getJson("{$this->base}/projects")->assertOk();
    $other = $this->actingAs(User::factory()->create()->fresh())->postJson('/api/v1/organizations', ['name' => 'Other'])->json('data.id');
    $foreign = $this->getJson("/api/v1/organizations/{$other}/projects")->json('data.0.id');
    $this->actingAs($this->owner)->putJson("{$this->base}/current-project", ['project_id' => $foreign])->assertNotFound();
    $this->actingAs($this->owner)->postJson("{$this->base}/virtual-machines", order(['project_id' => $foreign]))->assertUnprocessable()->assertJsonValidationErrors('project_id');
});

it('reads running machines\' metrics every few minutes, works out rates, charts them per range and keeps 30 days', function (): void {
    $this->travelTo(now()->startOfDay()->addHour());   // well inside a 6-hour bucket, whatever the time the tests run at
    $id = runningMachine();
    $metrics = fn (string $range = '1h') => $this->getJson("{$this->base}/virtual-machines/{$id}/metrics?range={$range}")->assertOk()->json('data');

    $this->artisan('platform:machines:metrics')->assertSuccessful();
    $this->artisan('platform:machines:metrics')->assertSuccessful();   // same minute: no second reading
    expect(DB::table('machine_metrics')->count())->toBe(1)
        ->and(DB::table('machine_metrics')->value('disk_read_kbps'))->toBeNull();   // a rate needs two readings

    $this->travel(5)->minutes();
    $this->artisan('platform:machines:metrics')->assertSuccessful();
    $second = DB::table('machine_metrics')->orderByDesc('sampled_at')->first();
    expect((float) $second->disk_read_kbps)->toBeGreaterThan(0)->and((float) $second->net_out_kbps)->toBeGreaterThan(0);

    $data = $metrics();
    expect($data['latest']['cpu_percent'])->toBeGreaterThan(0)->toBeLessThan(100)
        ->and($data['latest']['memory_total_mb'])->toBe(Size::query()->where('code', 'starter')->value('memory_mb'))
        ->and($data['latest']['memory_used_mb'])->toBeLessThan($data['latest']['memory_total_mb'])
        ->and($data['points'])->toHaveCount(2)->and($data['bucket'])->toBe('5 minutes');
    expect($metrics('30d')['points'])->toHaveCount(1);   // both readings fall in one 6-hour bucket
    $this->getJson("{$this->base}/virtual-machines/{$id}/metrics?range=1y")->assertUnprocessable()->assertJsonValidationErrors('range');

    // Another organization never sees it.
    $this->actingAs(User::factory()->create());
    $this->getJson("{$this->base}/virtual-machines/{$id}/metrics")->assertNotFound();
    $this->actingAs($this->owner);

    // Stopped: nothing read, and no "now".
    $this->postJson("{$this->base}/virtual-machines/{$id}/stop")->assertOk();
    $this->travel(9)->seconds();
    $this->getJson("{$this->base}/virtual-machines/{$id}")->assertJsonPath('data.status', 'stopped');
    $this->travel(5)->minutes();
    $this->artisan('platform:machines:metrics')->assertSuccessful();
    expect(DB::table('machine_metrics')->count())->toBe(2)->and($metrics()['latest'])->toBeNull();

    $this->travel(31)->days();
    $this->artisan('platform:machines:metrics')->assertSuccessful();
    expect(DB::table('machine_metrics')->count())->toBe(0);
});

it('switches a machine to hourly at the end of its term, not before, and lets the customer cancel that', function (): void {
    $this->wallet = '20000.00';
    $id = $this->postJson("{$this->base}/virtual-machines", order(['billing_cycle' => 'monthly']))->assertCreated()->json('data.id');
    $this->travel(9)->seconds();
    $this->getJson("{$this->base}/virtual-machines/{$id}")->assertJsonPath('data.status', 'running');
    $renews = now()->addDays(20)->startOfSecond();
    $this->terms = [['subscription_item_id' => 'si_1', 'resource' => ['type' => 'compute.instance', 'external_id' => $id, 'name' => 'web'], 'cycle' => ['code' => 'monthly'],
        'period' => ['start' => now()->subDays(10)->toIso8601ZuluString(), 'end' => $renews->toIso8601ZuluString()], 'charged' => ['amount' => '999.00', 'currency' => 'INR'],
        'renews_at' => $renews->toIso8601ZuluString(), 'ends_at' => null, 'next_amount' => ['amount' => '999.00', 'currency' => 'INR']]];

    $this->postJson("{$this->base}/virtual-machines/{$id}/billing", ['billing_cycle' => 'hourly', 'timing' => 'term_end'])->assertOk()
        ->assertJsonPath('data.billing_cycle', 'monthly')->assertJsonPath('data.billing_switch.to', 'hourly')
        ->assertJsonPath('data.billing_switch.at', $renews->subMinutes(15)->toIso8601ZuluString());
    expect(collect($this->getJson("/api/v1/organizations/{$this->org}/billing/terms")->assertOk()->json('data'))->firstWhere('id', $id)['switch']['to'])->toBe('hourly');
    $this->deleteJson("{$this->base}/virtual-machines/{$id}/billing-switch")->assertOk()->assertJsonPath('data.billing_switch', null);
    $this->postJson("{$this->base}/virtual-machines/{$id}/billing", ['billing_cycle' => 'hourly', 'timing' => 'term_end'])->assertOk();

    $this->travel(19)->days();
    $this->artisan('platform:machines:billing-switches')->assertSuccessful();
    $this->getJson("{$this->base}/virtual-machines/{$id}")->assertJsonPath('data.billing_cycle', 'monthly');   // not yet
    $this->travel(1)->days();
    $this->artisan('platform:machines:billing-switches')->assertSuccessful();
    $this->getJson("{$this->base}/virtual-machines/{$id}")->assertJsonPath('data.billing_cycle', 'hourly')->assertJsonPath('data.billing_switch', null);
});

it('offers any of CloudBill\'s billing cycles: every 6 months, and 3 years paid monthly', function (): void {
    $this->cycles = [['code' => 'monthly', 'name' => 'Monthly', 'interval_unit' => 'month', 'interval_count' => 1, 'status' => 'active'],
        ['code' => 'annual', 'name' => 'Annual', 'interval_unit' => 'year', 'interval_count' => 1, 'status' => 'active'],
        ['code' => 'triennial', 'name' => 'Every 3 years', 'interval_unit' => 'year', 'interval_count' => 3, 'status' => 'active'],
        ['code' => 'semiannual', 'name' => 'Every 6 months', 'interval_unit' => 'month', 'interval_count' => 6, 'status' => 'active'],
        ['code' => 'hourly', 'name' => 'Hourly', 'interval_unit' => 'hour', 'interval_count' => 1, 'status' => 'active']];   // hourly is the portal's own
    Cache::flush();
    $this->rates += ['cloud.compute.plan.starter|semiannual' => '5500.00', 'cloud.compute.plan.starter|triennial' => '29990.00'];

    $catalog = $this->getJson("{$this->base}/catalog")->assertOk()->json('data');
    expect(collect($catalog['billing_cycles'])->map(fn (array $c) => "{$c['code']}:{$c['label']}:{$c['unit']}")->all())
        ->toBe(['hourly:Hourly:hour', 'monthly:Monthly:month', 'semiannual:Every 6 months:6 months', 'annual:Yearly:year', 'triennial:Every 3 years:3 years']);
    $starter = collect($catalog['sizes'])->firstWhere('code', 'starter');
    expect($starter['prices']['semiannual']['amount']['amount'])->toBe('5500.00')
        ->and(array_keys($starter['paid_monthly']))->toBe(['annual', 'triennial']);

    // Every 6 months: the machine's own rate; the IPv4 (no such price) stays monthly.
    $this->postJson("{$this->base}/virtual-machines/estimate", ['size_id' => $starter['id'], 'billing_cycle' => 'semiannual', 'public_ipv4' => true])
        ->assertOk()->assertJsonPath('data.period', '6 months')->assertJsonPath('data.total.amount', '5800.00');
    $six = $this->postJson("{$this->base}/virtual-machines", order(['billing_cycle' => 'semiannual', 'public_ipv4' => false]))->assertCreated()->assertJsonPath('data.billing_cycle', 'semiannual')->json('data.id');
    $this->postJson("{$this->base}/virtual-machines", order(['name' => 'web-02', 'billing_cycle' => 'semiannual', 'paid_monthly' => true]))->assertUnprocessable()->assertJsonValidationErrors(['paid_monthly']);   // no commitment for it
    $this->postJson("{$this->base}/virtual-machines", order(['name' => 'web-03', 'billing_cycle' => 'every-decade']))->assertUnprocessable()->assertJsonValidationErrors(['billing_cycle']);

    // Three years paid monthly: 36 instalments, registered under the 3-year commitment.
    $this->postJson("{$this->base}/virtual-machines/estimate", ['size_id' => $starter['id'], 'billing_cycle' => 'triennial', 'paid_monthly' => true, 'public_ipv4' => false])
        ->assertOk()->assertJsonPath('data.instalments.count', 36)->assertJsonPath('data.instalments.first.amount', '833.05');
    $three = $this->postJson("{$this->base}/virtual-machines", order(['name' => 'web-04', 'billing_cycle' => 'triennial', 'paid_monthly' => true, 'public_ipv4' => false]))->assertCreated()->json('data.id');
    $this->travel(9)->seconds();
    $this->getJson("{$this->base}/virtual-machines/{$six}")->assertJsonPath('data.status', 'running');
    $this->getJson("{$this->base}/virtual-machines/{$three}")->assertJsonPath('data.status', 'running');
    $registered = collect($this->sent)->filter(fn (Request $r) => str_ends_with($r->url(), '/resources') && $r['external_resource_type'] === 'compute.instance')->keyBy(fn (Request $r) => $r['external_resource_id']);
    expect($registered[$six]['billing_cycle'])->toBe('semiannual')->and($registered[$six]->data())->not->toHaveKey('commitment')
        ->and($registered[$three]['billing_cycle'])->toBe('triennial')->and($registered[$three]['commitment'])->toBe('cloud.compute.plan.starter.3y');
});

it('bills a year paid monthly: each yearly part committed, the first instalment checked, left only when the year ends', function (): void {
    $this->postJson("{$this->base}/virtual-machines", order(['billing_cycle' => 'monthly', 'paid_monthly' => true]))->assertUnprocessable()->assertJsonValidationErrors(['paid_monthly']);
    // Now: the machine's and its new network's first instalments (10990 / 12, 4990 / 12) and a month of the IPv4 (no yearly price).
    $this->wallet = '1500.00';
    $this->postJson("{$this->base}/virtual-machines", order(['billing_cycle' => 'annual', 'paid_monthly' => true]))->assertUnprocessable()
        ->assertJsonValidationErrors(['billing_cycle' => 'first monthly instalment is charged now: INR 1631.66']);
    $this->postJson("{$this->base}/virtual-machines/estimate", ['size_id' => Size::query()->where('code', 'starter')->value('id'), 'billing_cycle' => 'annual', 'paid_monthly' => true, 'public_ipv4' => false])
        ->assertOk()->assertJsonPath('data.instalments.first.amount', '915.83')->assertJsonPath('data.instalments.total.amount', '10990.00')->assertJsonPath('data.instalments.count', 12)
        ->assertJsonPath('data.paid_monthly.annual.early_termination', 'remaining_installments')->assertJsonPath('data.instalments.now.amount', '915.83');

    $this->wallet = '20000.00';
    $id = $this->postJson("{$this->base}/virtual-machines", order(['billing_cycle' => 'annual', 'paid_monthly' => true]))->assertCreated()->assertJsonPath('data.paid_monthly', true)->json('data.id');
    $this->travel(9)->seconds();
    $this->getJson("{$this->base}/virtual-machines/{$id}")->assertJsonPath('data.status', 'running');
    $registered = collect($this->sent)->filter(fn (Request $r) => str_ends_with($r->url(), '/resources'))->keyBy(fn (Request $r) => $r['external_resource_type']);
    expect($registered['compute.instance']['commitment'])->toBe('cloud.compute.plan.starter.monthly')
        ->and($registered['network.network']['commitment'])->toBe('cloud.network.type.isolated-standard.monthly')
        ->and($registered['network.ip_address']->data())->not->toHaveKey('commitment');   // monthly: no yearly IPv4 price
    $sizes = collect($this->getJson("{$this->base}/catalog")->json('data.sizes'))->keyBy('code');
    expect($sizes['starter']['paid_monthly']['annual']['early_termination'])->toBe('remaining_installments')->and($sizes['standard']['paid_monthly'])->toBeNull();

    // During the year it changes billing only when the year ends.
    $this->terms = [['subscription_item_id' => 'si_1', 'resource' => ['type' => 'compute.instance', 'external_id' => $id, 'name' => 'web-prod-01'], 'cycle' => ['code' => 'annual'],
        'period' => ['start' => now()->toIso8601ZuluString(), 'end' => now()->addYear()->toIso8601ZuluString()], 'charged' => null, 'renews_at' => now()->addMonth()->toIso8601ZuluString(),
        'ends_at' => null, 'next_amount' => ['amount' => '10990.00', 'currency' => 'INR'], 'commitment' => ['term' => ['start' => now()->toIso8601ZuluString(), 'end' => now()->addYear()->toIso8601ZuluString()],
            'total' => ['amount' => '10990.00', 'currency' => 'INR'], 'installments' => ['count' => 12, 'invoiced' => 1, 'next' => null], 'downgrade' => 'keep_commitment',
            'early_termination' => 'remaining_installments', 'early_termination_fee_now' => ['amount' => '10074.17', 'currency' => 'INR'], 'auto_renew' => true]]];
    $this->postJson("{$this->base}/virtual-machines/{$id}/billing", ['billing_cycle' => 'hourly'])->assertStatus(409)->assertJsonPath('message', fn (string $m) => str_contains($m, 'paid monthly over its term'));
    $this->getJson("{$this->base}/billing/terms")->assertJsonPath('data.0.commitment.early_termination_fee_now.amount', '10074.17');
    $this->postJson("{$this->base}/virtual-machines/{$id}/billing", ['billing_cycle' => 'hourly', 'timing' => 'term_end'])->assertOk();
    expect(Machine::query()->find($id)->billing_switch_at->isAfter(now()->addMonths(11)))->toBeTrue();   // the year's end, not a monthly renewal
    $this->travelTo(now()->addYear()->subMinutes(10));
    $this->artisan('platform:machines:billing-switches')->assertSuccessful();
    $switched = collect($this->sent)->filter(fn (Request $r) => str_ends_with($r->url(), '/resource-events') && $r['external_resource_type'] === 'compute.instance')->last();
    expect($switched->data())->toHaveKey('commitment')->and($switched['commitment'])->toBeNull()->and($switched->data())->not->toHaveKey('changes')->and($switched['billing_cycle'])->toBe('hourly');
    expect(Machine::query()->find($id))->billing_cycle->toBe('hourly')->paid_monthly->toBeFalse();
});

it('changes a volume\'s and a network\'s billing now or when the term ends; a boot disk follows its machine', function (): void {
    Size::query()->where('code', 'c2-4')->update(['cloudbill_offering' => 'cloud.compute.plan.c2-4', 'cloudbill_charge_type' => 'usage', 'cloudbill_meter' => 'compute.instance.hours',
        'price_unit' => 'hour', 'term_offering' => 'cloud.compute.plan.c2-4', 'is_enabled' => true]);
    $this->rates += ['cloud.compute.plan.c2-4|' => '2.56', 'cloud.compute.plan.c2-4|monthly' => '1499.00'];
    $events = fn (string $id) => collect($this->sent)->filter(fn (Request $r) => str_ends_with($r->url(), '/resource-events') && $r['external_resource_id'] === $id)->values();

    // A machine with a boot disk: its billing change moves the boot disk too, which can't be changed on its own.
    $machine = $this->postJson("{$this->base}/virtual-machines", order(['size_id' => Size::query()->where('code', 'c2-4')->value('id'), 'boot_disk_gb' => 40, 'public_ipv4' => false]))->assertCreated()->json('data.id');
    $this->travel(9)->seconds();
    $this->getJson("{$this->base}/virtual-machines/{$machine}")->assertJsonPath('data.status', 'running');
    $boot = Volume::query()->where('machine_id', $machine)->where('kind', 'boot')->sole();
    $this->postJson("{$this->base}/volumes/{$boot->id}/billing", ['billing_cycle' => 'monthly'])->assertStatus(409);
    $this->postJson("{$this->base}/virtual-machines/{$machine}/billing", ['billing_cycle' => 'monthly'])->assertOk();
    expect($boot->refresh()->billing_cycle)->toBe('monthly')->and($events($boot->id)->last()->data())->not->toHaveKey('changes')->and($events($boot->id)->last()['billing_cycle'])->toBe('monthly');

    // A data volume: monthly now, then back to hourly when its term ends (made by the volumes' sync).
    $volume = $this->postJson("{$this->base}/volumes", ['name' => 'data-01', 'region_id' => Region::query()->where('code', 'in-mum-1')->value('id'), 'size_gb' => 100])->assertCreated()->json('data.id');
    $this->travel(9)->seconds();
    $this->getJson("{$this->base}/volumes/{$volume}")->assertJsonPath('data.status', 'available');
    expect($this->owner->notifications()->get()->map(fn ($n) => $n->data['title'])->all())->toContain('data-01 is ready');   // its creator hears (boot disks don't: their machine does)
    $this->postJson("{$this->base}/volumes/{$volume}/billing", ['billing_cycle' => 'monthly'])->assertOk()->assertJsonPath('data.billing_cycle', 'monthly');
    expect($events($volume)->last()['event_id'])->toBe("billing:storage.volume:{$volume}:1")->and($events($volume)->last()['billing_cycle'])->toBe('monthly');
    $this->terms = [['subscription_item_id' => 'si_v', 'resource' => ['type' => 'storage.volume', 'external_id' => $volume, 'name' => 'data-01'], 'cycle' => ['code' => 'monthly'],
        'period' => ['start' => now()->toIso8601ZuluString(), 'end' => now()->addMonth()->toIso8601ZuluString()], 'charged' => ['amount' => '800.00', 'currency' => 'INR'],
        'renews_at' => now()->addMonth()->toIso8601ZuluString(), 'ends_at' => null, 'next_amount' => ['amount' => '800.00', 'currency' => 'INR']]];
    $this->postJson("{$this->base}/volumes/{$volume}/billing", ['billing_cycle' => 'hourly', 'timing' => 'term_end'])->assertOk()
        ->assertJsonPath('data.billing_cycle', 'monthly')->assertJsonPath('data.billing_switch.to', 'hourly');
    $this->artisan('platform:volumes:sync')->assertSuccessful();
    expect(Volume::query()->find($volume)->billing_cycle)->toBe('monthly');   // not yet
    $this->travelTo(now()->addMonth()->subMinutes(10));
    $this->artisan('platform:volumes:sync')->assertSuccessful();
    expect(Volume::query()->find($volume))->billing_cycle->toBe('hourly')->billing_switch_to->toBeNull();
    expect($events($volume)->last()->data())->not->toHaveKey('changes')->and($events($volume)->last()['billing_cycle'])->toBe('hourly');   // back to its hourly price

    // The machine's network: yearly now.
    $network = Machine::query()->find($machine)->network_id;
    $this->postJson("{$this->base}/networks/{$network}/billing", ['billing_cycle' => 'annual'])->assertOk()->assertJsonPath('data.billing_cycle', 'annual');
    expect($events($network)->last()['event_id'])->toBe("billing:network.network:{$network}:1")->and($events($network)->last()['billing_cycle'])->toBe('annual');
});

it('previews a resize\'s new instalment and schedules a smaller size for the year\'s end under that rule', function (): void {
    foreach (['c2-4' => ['basic', '2.56', '9990.00'], 'c4-8' => ['standard', '5.12', '19990.00']] as $code => [$name, $rate, $year]) {
        Size::query()->where('code', $code)->update(['cloudbill_offering' => "compute.std.{$name}", 'cloudbill_charge_type' => 'usage', 'cloudbill_meter' => 'compute.instance.hours',
            'price_unit' => 'hour', 'term_offering' => "compute.std.{$name}.term", 'is_enabled' => true]);
        $this->rates += ["cloud.compute.plan.{$code}|" => $rate, "cloud.compute.plan.{$code}|annual" => $year];
    }
    [$basic, $standard] = [Size::query()->where('code', 'c2-4')->value('id'), Size::query()->where('code', 'c4-8')->value('id')];
    $id = $this->postJson("{$this->base}/virtual-machines", order(['size_id' => $standard, 'boot_disk_gb' => 40, 'public_ipv4' => false, 'billing_cycle' => 'annual', 'paid_monthly' => true]))->assertCreated()->json('data.id');
    $this->travel(9)->seconds();
    $this->getJson("{$this->base}/virtual-machines/{$id}")->assertJsonPath('data.status', 'running');
    BillingProfile::query()->where('organization_id', $this->org)->update(['cloudbill_subscription_id' => 'sub_1']);
    $end = now()->addYear();
    $term = fn (int $invoiced) => [['subscription_item_id' => 'si_1', 'resource' => ['type' => 'compute.instance', 'external_id' => $id, 'name' => 'web-prod-01'], 'cycle' => ['code' => 'annual'],
        'period' => ['start' => now()->toIso8601ZuluString(), 'end' => $end->toIso8601ZuluString()], 'charged' => null, 'renews_at' => $end->toIso8601ZuluString(), 'ends_at' => null,
        'next_amount' => ['amount' => '19990.00', 'currency' => 'INR'], 'commitment' => ['term' => ['start' => now()->toIso8601ZuluString(), 'end' => $end->toIso8601ZuluString()],
            'total' => ['amount' => '19990.00', 'currency' => 'INR'], 'installments' => ['count' => 12, 'invoiced' => $invoiced, 'next' => ['due_at' => null, 'amount' => ['amount' => '1665.83', 'currency' => 'INR']]],
            'downgrade' => 'term_end', 'early_termination' => 'remaining_installments', 'early_termination_fee_now' => ['amount' => '0.00', 'currency' => 'INR'], 'auto_renew' => true]]];
    $this->terms = $term(1);

    // A smaller size under "only when the year ends": not now; schedule it.
    $this->getJson("{$this->base}/virtual-machines/{$id}/resize-preview?size_id={$basic}")->assertOk()
        ->assertJsonPath('data.direction', 'down')->assertJsonPath('data.allowed_now', false)->assertJsonPath('data.before.instalment.amount', '1665.83');
    $this->postJson("{$this->base}/virtual-machines/{$id}/resize", ['size_id' => $basic, 'timing' => 'term_end'])->assertOk()->assertJsonPath('data.scheduled_resize.size.name', 'Basic');

    // Just before the year ends (every instalment invoiced): stopped, resized, started again — a step a run.
    $this->terms = $term(12);
    $this->travelTo($end->subMinutes(30));
    $this->artisan('platform:machines:billing-switches')->assertSuccessful();
    $this->travel(9)->seconds();
    expect(Machine::query()->find($id)->status)->toBe(MachineStatus::Stopping);   // the stop is under way
    $this->getJson("{$this->base}/virtual-machines/{$id}")->assertJsonPath('data.status', 'stopped');
    $this->artisan('platform:machines:billing-switches')->assertSuccessful();
    $this->travel(9)->seconds();
    $this->getJson("{$this->base}/virtual-machines/{$id}")->assertJsonPath('data.size.id', $basic);
    $this->artisan('platform:machines:billing-switches')->assertSuccessful();
    $this->travel(9)->seconds();
    $this->getJson("{$this->base}/virtual-machines/{$id}")->assertJsonPath('data.status', 'running')->assertJsonPath('data.scheduled_resize', null);

    // A bigger size: allowed now, with CloudBill's exact next instalment.
    $this->getJson("{$this->base}/virtual-machines/{$id}/resize-preview?size_id={$standard}")->assertOk()
        ->assertJsonPath('data.direction', 'up')->assertJsonPath('data.allowed_now', true)->assertJsonPath('data.after.instalment.amount', '1150.69');
});

it('keeps SSH keys to a project or the whole organization', function (): void {
    $other = $this->postJson("{$this->base}/projects", ['name' => 'Staging'])->assertCreated()->json('data.id');
    $default = DB::table('projects')->where('organization_id', $this->org)->where('is_default', true)->value('id');
    $staging = $this->postJson("{$this->base}/ssh-keys", ['name' => 'staging', 'project_id' => $other,
        'public_key' => 'ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIBV0YfHnuQZzI2bXy4VSDT0e4CyM+38n0b1V3XvLyX8M staging'])->assertCreated()->assertJsonPath('data.project.name', 'Staging')->json('data.id');

    expect(collect($this->getJson("{$this->base}/ssh-keys?project_id={$default}")->json('data'))->pluck('name')->all())->toBe(['laptop'])   // the organization's, not Staging's
        ->and(collect($this->getJson("{$this->base}/ssh-keys?project_id={$other}")->json('data'))->pluck('name')->sort()->values()->all())->toBe(['laptop', 'staging']);
    $this->postJson("{$this->base}/virtual-machines", order(['ssh_key_id' => $staging]))->assertUnprocessable()->assertJsonValidationErrors('ssh_key_id');   // the default project
    $this->postJson("{$this->base}/ssh-keys", ['name' => 'x', 'project_id' => (string) Str::uuid(), 'public_key' => ED25519])->assertUnprocessable()->assertJsonValidationErrors('project_id');
});

it('marks resources the cloud no longer has as gone after an hour, ending their billing, and remakes a vanished account', function (): void {
    $machine = runningMachine();
    $row = Machine::query()->findOrFail($machine);
    $mumbai = Region::query()->where('code', 'in-mum-1')->value('id');
    $volume = $this->postJson("{$this->base}/volumes", ['name' => 'gone-data', 'region_id' => $mumbai, 'size_gb' => 20])->assertCreated()->json('data.id');
    $this->travel(9)->seconds();
    $this->getJson("{$this->base}/volumes/{$volume}")->assertJsonPath('data.status', 'available');
    $this->artisan('platform:machines:sync')->assertSuccessful();

    // The cloud was reset: the machine and the volume are no longer there.
    DB::table('sim_virtual_machines')->where('id', $row->provider_vm_id)->update(['state' => 'Destroyed']);   // destroyed outside the portal
    DB::table('sim_volumes')->where('id', Volume::query()->findOrFail($volume)->provider_volume_id)->delete();
    $this->artisan('platform:cloud:reconcile')->assertSuccessful();
    expect(Machine::query()->findOrFail($machine)->status->value)->toBe('running')->and(Machine::query()->findOrFail($machine)->missing_since)->not->toBeNull();   // once is not enough

    $this->travel(61)->minutes();
    $this->artisan('platform:cloud:reconcile')->assertSuccessful();
    $this->getJson("{$this->base}/virtual-machines/{$machine}")->assertJsonPath('data.status', 'destroyed');
    $this->getJson("{$this->base}/volumes/{$volume}")->assertJsonPath('data.status', 'deleted');
    expect(Machine::query()->findOrFail($machine)->failure_message)->toBe('It no longer exists in the cloud.')
        ->and(collect($this->sent)->filter(fn (Request $r) => str_ends_with($r->url(), '/resource-events') && $r['type'] === 'terminated' && $r['external_resource_id'] === $machine))->toHaveCount(1)
        ->and(Network::query()->findOrFail($row->network_id)->missing_since)->toBeNull();   // still there: untouched

    // Its account vanished too: the next order makes it again instead of failing.
    $account = DB::table('cloud_accounts')->value('provider_account');
    DB::table('sim_accounts')->delete();
    Cache::flush();
    $this->postJson("{$this->base}/networks", ['name' => 'after-reset', 'region_id' => $mumbai, 'offering_id' => standardOffering(), 'cidr' => '10.40.0.0/24'])->assertCreated();
    expect(DB::table('sim_accounts')->where('name', $account)->exists())->toBeTrue()
        ->and(Network::query()->where('name', 'after-reset')->firstOrFail()->provider_network_id)->not->toStartWith(Networks::PENDING);
});

it('makes new resources in the cloud after the order\'s response, once, and fails those never made', function (): void {
    $mumbai = Region::query()->where('code', 'in-mum-1')->value('id');
    $network = $this->postJson("{$this->base}/networks", ['name' => 'later', 'region_id' => $mumbai, 'offering_id' => standardOffering(), 'cidr' => '10.30.0.0/24'])->assertCreated()->json('data.id');
    $made = Network::query()->findOrFail($network);
    expect($made->provider_network_id)->not->toStartWith(Networks::PENDING)->and($made->pending_operation)->toBeNull()
        ->and(app(Networks::class)->provision($network)->provider_network_id)->toBe($made->provider_network_id)   // claimed once: no second network
        ->and(DB::table('sim_networks')->where('name', 'later')->count())->toBe(1);

    // A machine whose deploy never started (its process stopped) fails after a while instead of waiting for ever.
    $machine = runningMachine();
    Machine::query()->whereKey($machine)->update(['status' => 'provisioning', 'pending_operation' => 'deploy', 'provider_job_id' => null, 'provider_vm_id' => null, 'created_at' => now()->subMinutes(11)]);
    $this->getJson("{$this->base}/virtual-machines/{$machine}")->assertJsonPath('data.status', 'failed');
    Network::query()->whereKey($network)->update(['pending_operation' => 'create', 'provider_network_id' => Networks::PENDING.Str::uuid7(), 'created_at' => now()->subMinutes(11)]);
    $this->getJson("{$this->base}/networks/{$network}")->assertJsonPath('data.status', 'deleted')->assertJsonPath('data.failure_message', 'It could not be made in the cloud. Try again.');
});

it('makes resources in each portal project\'s own CloudStack project when the connection maps projects', function (): void {
    DB::table('connections')->update(['settings' => json_encode(['project_mapping' => 'per_project'])]);
    $staging = $this->postJson("{$this->base}/projects", ['name' => 'Staging'])->assertCreated()->json('data.id');
    $machine = runningMachine();
    $row = Machine::query()->findOrFail($machine);
    $network = Network::query()->findOrFail($row->network_id);
    $cloudProject = DB::table('cloud_projects')->where('project_id', $row->project_id)->value('provider_project_id');
    expect($cloudProject)->not->toBeNull()
        ->and(DB::table('sim_projects')->where('id', $cloudProject)->value('account'))->toBe(DB::table('cloud_accounts')->value('provider_account'))
        ->and($network->provider_project)->toBe($cloudProject)->and($row->provider_project)->toBe($cloudProject)
        ->and(DB::table('sim_networks')->where('id', $network->provider_network_id)->value('project_id'))->toBe($cloudProject)
        ->and(DB::table('sim_virtual_machines')->where('id', $row->provider_vm_id)->value('project_id'))->toBe($cloudProject);

    // Another portal project gets its own cloud project; a volume for the machine follows the machine's.
    $mumbai = Region::query()->where('code', 'in-mum-1')->value('id');
    $spare = $this->postJson("{$this->base}/volumes", ['name' => 'spare', 'region_id' => $mumbai, 'size_gb' => 20, 'project_id' => $staging])->assertCreated()->json('data.id');
    $data = $this->postJson("{$this->base}/volumes", ['name' => 'data-1', 'region_id' => $mumbai, 'size_gb' => 20, 'virtual_machine_id' => $machine])->assertCreated()->json('data.id');
    $this->travel(9)->seconds();
    $this->getJson("{$this->base}/volumes/{$spare}")->assertJsonPath('data.status', 'available');
    $stagingProject = DB::table('cloud_projects')->where('project_id', $staging)->value('provider_project_id');
    expect(DB::table('sim_projects')->where('id', $stagingProject)->value('name'))->toBe('staging-'.substr($staging, -12))   // findable by the portal project's name
        ->and($stagingProject)->not->toBeNull()->not->toBe($cloudProject)
        ->and(DB::table('volumes')->where('id', $spare)->value('provider_project'))->toBe($stagingProject)
        ->and(DB::table('volumes')->where('id', $data)->value('provider_project'))->toBe($cloudProject)
        ->and(DB::table('sim_projects')->count())->toBe(2);

    // Renaming the portal project renames its cloud project.
    $this->patchJson("{$this->base}/projects/{$staging}", ['name' => 'Staging EU'])->assertOk();
    expect(DB::table('sim_projects')->where('id', $stagingProject)->value('name'))->toBe('staging-eu-'.substr($staging, -12));

    // Account-level VPN can't reach them.
    $this->getJson("{$this->base}/networks/{$network->id}/remote-access-vpn")->assertJsonPath('data.available', false)->assertJsonPath('data.unavailable_reason', fn (string $r) => str_contains($r, 'cloud project'));

    // Switched off, new resources go back under the account; existing ones stay where they were made.
    DB::table('connections')->update(['settings' => json_encode(['project_mapping' => 'none'])]);
    $plain = $this->postJson("{$this->base}/volumes", ['name' => 'plain', 'region_id' => $mumbai, 'size_gb' => 20])->assertCreated()->json('data.id');
    expect(DB::table('volumes')->where('id', $plain)->value('provider_project'))->toBeNull()
        ->and(Network::query()->findOrFail($network->id)->provider_project)->toBe($cloudProject);
    $this->travel(9)->seconds();
    $this->getJson("{$this->base}/volumes/{$plain}")->assertJsonPath('data.status', 'available');
    $this->postJson("{$this->base}/volumes/{$plain}/attach", ['virtual_machine_id' => $machine])->assertUnprocessable()->assertJsonValidationErrors(['virtual_machine_id' => 'different cloud projects']);

    // Emptied and deleted, the portal project takes its cloud project with it.
    DB::table('connections')->update(['settings' => json_encode(['project_mapping' => 'per_project'])]);
    $this->deleteJson("{$this->base}/volumes/{$spare}")->assertOk();
    $this->travel(9)->seconds();
    $this->getJson("{$this->base}/volumes/{$spare}")->assertJsonPath('data.status', 'deleted');
    $this->deleteJson("{$this->base}/projects/{$staging}")->assertSuccessful();
    expect(DB::table('sim_projects')->where('id', $stagingProject)->exists())->toBeFalse()
        ->and(DB::table('sim_projects')->where('id', $cloudProject)->exists())->toBeTrue()
        ->and(DB::table('volumes')->where('id', $spare)->value('project_id'))->toBe($staging);   // its history keeps the deleted project
    $this->postJson("{$this->base}/projects", ['name' => 'Staging EU'])->assertCreated();   // the name is free again
});

it('keeps a member limited to some projects to those', function (): void {
    $machine = runningMachine();   // in the default project
    $staging = $this->postJson("{$this->base}/projects", ['name' => 'Staging'])->assertCreated()->json('data.id');
    $dev = User::factory()->create()->fresh();
    $member = Member::query()->create(['organization_id' => $this->org, 'user_id' => $dev->id, 'role' => 'member'])->id;
    $this->putJson("{$this->base}/members/{$member}/projects", ['all_projects' => false, 'project_ids' => [$staging]])->assertOk()
        ->assertJsonPath('data.all_projects', false)->assertJsonPath('data.project_ids', [$staging]);

    $this->actingAs($dev);
    expect($this->getJson("{$this->base}/projects")->json('data.*.name'))->toBe(['Staging'])
        ->and($this->getJson("{$this->base}/virtual-machines")->json('data'))->toBe([]);
    $this->getJson("{$this->base}/virtual-machines/{$machine}")->assertNotFound();
    $created = $this->postJson("{$this->base}/virtual-machines", order(['name' => 'stage-01']))->assertCreated();   // lands in Staging, its only project
    expect(Machine::query()->find($created->json('data.id'))->project_id)->toBe($staging);
    $default = DB::table('projects')->where('organization_id', $this->org)->where('is_default', true)->value('id');
    $this->postJson("{$this->base}/virtual-machines", order(['name' => 'x-01', 'project_id' => $default]))->assertUnprocessable()->assertJsonValidationErrors('project_id');
    $this->putJson("{$this->base}/members/{$member}/projects", ['all_projects' => true])->assertForbidden();   // members can't change it

    $this->actingAs($this->owner)->putJson("{$this->base}/members/{$member}/projects", ['all_projects' => true])->assertOk();
    $this->actingAs($dev)->getJson("{$this->base}/virtual-machines/{$machine}")->assertOk();
});

it('keeps a project within its own limits', function (): void {
    $staging = $this->postJson("{$this->base}/projects", ['name' => 'Staging'])->assertCreated()->json('data.id');
    $caps = $this->putJson("{$this->base}/projects/{$staging}/quotas", ['limits' => [['resource' => 'compute.machines', 'limit' => 1], ['resource' => 'compute.vcpus', 'limit' => null],
        ['resource' => 'storage.disk_gb', 'limit' => 30]]])->assertOk()->json('data');
    expect(collect($caps)->keyBy('key')->map(fn (array $r) => $r['project']['limit'])->only(['compute.machines', 'compute.vcpus', 'storage.disk_gb'])->all())
        ->toBe(['compute.machines' => 1, 'compute.vcpus' => null, 'storage.disk_gb' => 30]);

    $this->postJson("{$this->base}/virtual-machines", order(['name' => 'stage-01', 'project_id' => $staging]))->assertCreated();
    $this->postJson("{$this->base}/virtual-machines", order(['name' => 'stage-02', 'project_id' => $staging]))->assertUnprocessable()
        ->assertJsonValidationErrors(['size_id' => "This would use 2 of Staging's 1 machines."]);
    $this->postJson("{$this->base}/virtual-machines", order(['name' => 'web-02']))->assertCreated();   // the default project has none of its own
    $mumbai = Region::query()->where('code', 'in-mum-1')->value('id');
    $this->postJson("{$this->base}/volumes", ['name' => 'big', 'region_id' => $mumbai, 'size_gb' => 50, 'project_id' => $staging])->assertUnprocessable()
        ->assertJsonValidationErrors(['size_gb' => "of Staging's 30 GB"]);

    $dev = User::factory()->create()->fresh();
    Member::query()->create(['organization_id' => $this->org, 'user_id' => $dev->id, 'role' => 'member']);
    $this->actingAs($dev)->putJson("{$this->base}/projects/{$staging}/quotas", ['limits' => [['resource' => 'compute.machines', 'limit' => 9]]])->assertForbidden();
    $this->actingAs($dev)->getJson("{$this->base}/projects/{$staging}/quotas")->assertOk();   // seeing them is fine
});

it('resets a stopped Windows machine\'s password, shown once and never kept', function (): void {
    $windows = Image::query()->where('name', 'Windows Server 2022')->sole();
    $id = $this->postJson("{$this->base}/virtual-machines", order(['name' => 'win-01', 'image_id' => $windows->id, 'ssh_key_id' => null, 'public_ipv4' => false]))->assertCreated()->json('data.id');
    $this->travel(9)->seconds();
    $this->getJson("{$this->base}/virtual-machines/{$id}")->assertJsonPath('data.status', 'running');
    $this->postJson("{$this->base}/virtual-machines/{$id}/reset-password")->assertConflict();   // running

    $this->postJson("{$this->base}/virtual-machines/{$id}/stop")->assertOk();
    $this->travel(9)->seconds();
    $this->getJson("{$this->base}/virtual-machines/{$id}")->assertJsonPath('data.status', 'stopped');
    $password = $this->postJson("{$this->base}/virtual-machines/{$id}/reset-password")->assertOk()->json('data.password');
    expect($password)->toBeString()->toHaveLength(20)
        ->and(json_encode(Machine::query()->find($id)->toArray()))->not->toContain($password);
    $this->postJson("{$this->base}/virtual-machines/{$id}/start")->assertConflict();   // still setting it
    $this->travel(9)->seconds();
    $this->getJson("{$this->base}/virtual-machines/{$id}")->assertJsonPath('data.status', 'stopped');
    $this->postJson("{$this->base}/virtual-machines/{$id}/start")->assertOk();

    $this->postJson("{$this->base}/virtual-machines/".runningMachine().'/reset-password')->assertConflict();   // Linux: SSH keys
});

it('takes, reverts and deletes volume snapshots, billed per GB-hour while they exist', function (): void {
    $machine = runningMachine();
    $volume = $this->postJson("{$this->base}/volumes", ['name' => 'data-1', 'region_id' => Region::query()->where('code', 'in-mum-1')->value('id'), 'size_gb' => 50, 'virtual_machine_id' => $machine])->assertCreated()->json('data.id');
    $this->travel(9)->seconds();
    $this->getJson("{$this->base}/volumes/{$volume}");
    $this->travel(9)->seconds();
    $this->getJson("{$this->base}/volumes/{$volume}")->assertJsonPath('data.status', 'attached');

    $this->getJson("{$this->base}/snapshots?kind=volume&volume_id={$volume}")->assertOk()->assertJsonPath('data', [])->assertJsonPath('meta.offered', true)
        ->assertJsonPath('meta.per_gb.monthly.amount', '1.46');   // 0.002 × 730 hours
    $snapshot = $this->postJson("{$this->base}/snapshots", ['volume_id' => $volume, 'name' => 'before upgrade'])->assertCreated()->assertJsonPath('data.status', 'creating')->json('data.id');
    $this->postJson("{$this->base}/snapshots", ['volume_id' => $volume, 'name' => 'before upgrade'])->assertUnprocessable()->assertJsonValidationErrors('name');
    $this->travel(9)->seconds();
    $this->getJson("{$this->base}/snapshots?kind=volume&volume_id={$volume}")->assertJsonPath('data.0.status', 'ready');
    Http::assertSent(fn (Request $r): bool => str_ends_with($r->url(), '/resources') && $r['external_resource_type'] === 'storage.snapshot' && $r['external_resource_id'] === $snapshot && $r['quantity'] === '50');

    $this->postJson("{$this->base}/snapshots/{$snapshot}/revert")->assertConflict();   // its machine is running
    $this->postJson("{$this->base}/virtual-machines/{$machine}/stop")->assertOk();
    $this->travel(9)->seconds();
    $this->getJson("{$this->base}/virtual-machines/{$machine}")->assertJsonPath('data.status', 'stopped');
    $this->postJson("{$this->base}/snapshots/{$snapshot}/revert")->assertOk()->assertJsonPath('data.status', 'reverting');
    $this->travel(9)->seconds();
    $this->getJson("{$this->base}/snapshots?kind=volume&volume_id={$volume}")->assertJsonPath('data.0.status', 'ready');

    // A new volume from it: its size and class, in its region and project, billed as a new volume.
    $copy = $this->postJson("{$this->base}/snapshots/{$snapshot}/volume", ['name' => 'data-restored'])->assertCreated()->assertJsonPath('data.size_gb', 50)
        ->assertJsonPath('data.status', 'creating')->json('data.id');
    $this->travel(9)->seconds();
    $this->getJson("{$this->base}/volumes/{$copy}")->assertJsonPath('data.status', 'available');
    expect(DB::table('sim_volumes')->where('id', Volume::query()->findOrFail($copy)->provider_volume_id)->value('size_gb'))->toBe(50);
    Http::assertSent(fn (Request $r): bool => str_ends_with($r->url(), '/resources') && $r['external_resource_type'] === 'storage.volume' && $r['external_resource_id'] === $copy);

    $this->deleteJson("{$this->base}/snapshots/{$snapshot}")->assertOk()->assertJsonPath('data.status', 'deleting');
    $this->travel(9)->seconds();
    $this->artisan('platform:volumes:sync')->assertSuccessful();
    $this->getJson("{$this->base}/snapshots?kind=volume&volume_id={$volume}")->assertJsonPath('data', []);
    Http::assertSent(fn (Request $r): bool => str_ends_with($r->url(), '/resource-events') && $r['external_resource_id'] === $snapshot && $r['type'] === 'terminated');
});

it('takes a snapshot of a machine\'s disks, reverts it while stopped, and ends it with the machine', function (): void {
    $machine = runningMachine();
    $snapshot = $this->postJson("{$this->base}/snapshots", ['virtual_machine_id' => $machine, 'name' => 'base'])->assertCreated()
        ->assertJsonPath('data.kind', 'machine')->assertJsonPath('data.of.id', $machine)->json('data.id');
    $this->travel(9)->seconds();
    $this->getJson("{$this->base}/snapshots?kind=machine&q=base")->assertJsonPath('data.0.status', 'ready')->assertJsonPath('meta.total', 1);
    $this->getJson("{$this->base}/snapshots?kind=volume")->assertJsonPath('meta.total', 0);
    Http::assertSent(fn (Request $r): bool => str_ends_with($r->url(), '/resources') && $r['external_resource_type'] === 'storage.snapshot' && $r['external_resource_id'] === $snapshot);

    $this->postJson("{$this->base}/snapshots/{$snapshot}/revert")->assertConflict();   // running
    $this->postJson("{$this->base}/virtual-machines/{$machine}/stop")->assertOk();
    $this->travel(9)->seconds();
    $this->getJson("{$this->base}/virtual-machines/{$machine}")->assertJsonPath('data.status', 'stopped');
    $this->postJson("{$this->base}/snapshots/{$snapshot}/revert")->assertOk()->assertJsonPath('data.status', 'reverting');
    $this->travel(9)->seconds();
    $this->getJson("{$this->base}/snapshots?kind=machine")->assertJsonPath('data.0.status', 'ready');

    $this->deleteJson("{$this->base}/virtual-machines/{$machine}", ['confirm_name' => Machine::query()->find($machine)->name])->assertOk();
    $this->travel(9)->seconds();
    $this->getJson("{$this->base}/virtual-machines/{$machine}")->assertJsonPath('data.status', 'destroyed');
    $this->getJson("{$this->base}/snapshots?kind=machine")->assertJsonPath('meta.total', 0);
    Http::assertSent(fn (Request $r): bool => str_ends_with($r->url(), '/resource-events') && $r['external_resource_id'] === $snapshot && $r['type'] === 'terminated');
});

it('takes a coupon at checkout: the estimate shows it, the order redeems it, a bad code stops the order', function (): void {
    $starter = Size::query()->where('code', 'starter')->value('id');
    $monthly = $this->postJson("{$this->base}/virtual-machines/estimate", ['size_id' => $starter, 'public_ipv4' => false, 'billing_cycle' => 'monthly', 'coupon' => 'launch20'])->assertOk()
        ->assertJsonPath('data.coupon.name', 'Launch 20%')->json('data');
    expect($monthly['coupon']['applies'])->toBeTrue()
        ->and(bcsub($monthly['total']['amount'], $monthly['coupon']['discount']['amount'], 2))->toBe($monthly['total_after_coupon']['amount']);
    $this->postJson("{$this->base}/virtual-machines/estimate", ['size_id' => $starter, 'coupon' => 'NOPE'])->assertUnprocessable()
        ->assertJsonValidationErrors(['coupon' => "That code isn't valid."]);

    $before = Machine::query()->count();
    $this->postJson("{$this->base}/virtual-machines", order(['coupon' => 'NOPE']))->assertUnprocessable()->assertJsonValidationErrors('coupon');
    expect(Machine::query()->count())->toBe($before)
        ->and(collect($this->sent)->contains(fn (Request $r): bool => str_ends_with($r->url(), '/billing-accounts/ba_1/coupons')))->toBeFalse();

    $this->postJson("{$this->base}/virtual-machines", order(['coupon' => 'LAUNCH20']))->assertCreated()->assertJsonPath('data.coupon.applied', true);
    Http::assertSent(fn (Request $r): bool => str_ends_with($r->url(), '/billing-accounts/ba_1/coupons') && $r['code'] === 'LAUNCH20' && $r->hasHeader('Idempotency-Key'));
    $this->postJson("{$this->base}/volumes/estimate", ['size_gb' => 100, 'billing_cycle' => 'monthly', 'coupon' => 'LAUNCH20'])->assertOk()->assertJsonPath('data.coupon.code', 'LAUNCH20');
});

it('sums the dashboard from the portal: machines, vCPUs against the limit, volumes, networks and the newest machines', function (): void {
    runningMachine();
    $this->postJson("{$this->base}/virtual-machines", order(['name' => 'web-02']))->assertCreated();
    $data = $this->getJson("{$this->base}/dashboard")->assertOk()->json('data');
    expect($data['machines'])->toMatchArray(['count' => 2, 'stopped' => 0, 'max_vcpus' => app(Quotas::class)->limit($this->org, 'compute.vcpus')])
        ->and($data['machines']['vcpus'])->toBe(2 * Size::query()->where('code', 'starter')->value('cpu'))
        ->and($data['networks'])->toMatchArray(['count' => 1, 'regions' => 1])
        ->and(array_column($data['latest_machines'], 'name'))->toBe(['web-02', 'web-prod-01'])
        ->and($data['latest_machines'][1]['image']['os_family'])->toBe('linux');

    $dev = User::factory()->create()->fresh();
    Member::query()->create(['organization_id' => $this->org, 'user_id' => $dev->id, 'role' => 'billing']);
    $this->actingAs($dev)->getJson("{$this->base}/dashboard")->assertOk();
    $this->actingAs(User::factory()->create()->fresh())->getJson("{$this->base}/dashboard")->assertNotFound();
});

it('a suspension stops running machines and a resume starts exactly those again', function (): void {
    $web = $this->postJson("{$this->base}/virtual-machines", order())->assertCreated()->json('data.id');
    $idle = $this->postJson("{$this->base}/virtual-machines", order(['name' => 'idle-01']))->assertCreated()->json('data.id');
    $this->travel(9)->seconds();
    $this->artisan('platform:machines:sync')->assertSuccessful();
    $this->postJson("{$this->base}/virtual-machines/{$idle}/stop")->assertOk();
    $this->travel(9)->seconds();
    $this->artisan('platform:machines:sync')->assertSuccessful();
    $directive = fn (string $action) => ['id' => (string) Str::uuid(), 'action' => $action, 'scope' => 'billing_account', 'status' => 'requested', 'reason_code' => 'invoice_overdue',
        'billing_account' => ['id' => 'ba_1']];
    $acks = fn () => array_values(array_map(fn (Request $r) => $r['result'], array_filter($this->sent, fn (Request $r) => str_ends_with($r->url(), '/acknowledge'))));

    app(Enforcement::class)->receive($directive('suspend'));
    expect(Machine::query()->findOrFail($web)->status)->toBe(MachineStatus::Stopping)->and(Machine::query()->findOrFail($web)->stopped_for_enforcement)->toBeTrue()
        ->and(Machine::query()->findOrFail($idle)->stopped_for_enforcement)->toBeFalse()->and($acks())->toBe(['accepted', 'in_progress']);
    $this->travel(9)->seconds();
    $this->artisan('platform:machines:sync')->assertSuccessful();
    $this->artisan('platform:billing:enforcement')->assertSuccessful();
    expect($acks())->toBe(['accepted', 'in_progress', 'completed']);
    $this->postJson("{$this->base}/virtual-machines/{$web}/start")->assertStatus(409)->assertJsonPath('code', 'account_suspended');

    app(Enforcement::class)->receive($directive('resume'));
    expect(Machine::query()->findOrFail($web)->status)->toBe(MachineStatus::Starting)->and(Machine::query()->findOrFail($web)->stopped_for_enforcement)->toBeFalse()
        ->and(Machine::query()->findOrFail($idle)->status)->toBe(MachineStatus::Stopped)    // the one stopped by its owner stays stopped
        ->and(array_slice($acks(), 3))->toBe(['accepted', 'completed']);
});

it('a staff termination deletes machines, then volumes, snapshots and networks, until nothing is left', function (): void {
    $machine = runningMachine();
    $mumbai = Region::query()->where('code', 'in-mum-1')->value('id');
    $this->postJson("{$this->base}/volumes", ['name' => 'data-01', 'region_id' => $mumbai, 'size_gb' => 100, 'virtual_machine_id' => $machine])->assertCreated();
    $this->travel(20)->seconds();
    foreach (['platform:volumes:sync', 'platform:volumes:sync'] as $command) {
        $this->travel(9)->seconds();
        $this->artisan($command)->assertSuccessful();
    }
    $teardown = app(OrganizationTeardown::class);

    $rounds = 0;
    while (! $teardown->tearDown($this->org) && ++$rounds < 10) {
        $this->travel(9)->seconds();
        foreach (['platform:machines:sync', 'platform:volumes:sync', 'platform:networks:sync'] as $command) {
            $this->artisan($command)->assertSuccessful();
        }
    }

    expect($rounds)->toBeLessThan(10)
        ->and(Machine::query()->where('organization_id', $this->org)->pluck('status')->map->value->unique()->all())->toBe(['destroyed'])
        ->and(Volume::query()->where('organization_id', $this->org)->pluck('status')->map->value->unique()->all())->toBe(['deleted'])
        ->and(Network::query()->where('organization_id', $this->org)->pluck('status')->map->value->unique()->all())->toBe(['deleted']);
});

it('limits public IPv4 addresses, memory and a region of its own, and says which limit refused', function (): void {
    $size = Size::query()->where('code', 'starter')->sole();
    limits(['network.public_ipv4' => 1, 'compute.memory_gb' => 2 * (int) ceil($size->memory_mb / 1024)]);
    $this->postJson("{$this->base}/virtual-machines", order(['name' => 'web-01']))->assertCreated();
    $this->postJson("{$this->base}/virtual-machines", order(['name' => 'web-02']))->assertUnprocessable()
        ->assertJsonValidationErrors(['public_ipv4' => "This would use 2 of your organization's 1 public IPv4 addresses."]);
    $this->postJson("{$this->base}/virtual-machines", order(['name' => 'web-02', 'public_ipv4' => false]))->assertCreated();   // no address: fine
    $this->postJson("{$this->base}/virtual-machines", order(['name' => 'web-03', 'public_ipv4' => false]))->assertUnprocessable()
        ->assertJsonValidationErrors(['size_id' => 'GB of memory']);

    // Pune alone allows no machines; Mumbai is unaffected.
    limits(['compute.memory_gb' => 100]);
    $pune = Region::query()->where('code', 'in-pnq-1')->sole();
    app(Quotas::class)->setOverride($this->org, 'compute.machines', $pune->id, 0);
    $this->postJson("{$this->base}/virtual-machines", order(['name' => 'pnq-01', 'public_ipv4' => false, 'region_id' => $pune->id,
        'image_id' => Image::query()->where('name', 'Ubuntu 24.04 LTS')->value('id')]))->assertUnprocessable()
        ->assertJsonValidationErrors(['size_id' => 'This would use 1 of the 0 machines your organization can have in Pune 1.']);
    $this->postJson("{$this->base}/virtual-machines", order(['name' => 'web-03', 'public_ipv4' => false]))->assertCreated();
});

it('limits snapshots by count and by GB', function (): void {
    $machine = runningMachine();
    $volume = $this->postJson("{$this->base}/volumes", ['name' => 'data-1', 'region_id' => Region::query()->where('code', 'in-mum-1')->value('id'), 'size_gb' => 50, 'virtual_machine_id' => $machine])
        ->assertCreated()->json('data.id');
    $this->travel(18)->seconds();
    $this->getJson("{$this->base}/volumes/{$volume}");
    $this->travel(9)->seconds();
    $this->getJson("{$this->base}/volumes/{$volume}")->assertJsonPath('data.status', 'attached');
    limits(['storage.snapshots' => 5, 'storage.snapshot_gb' => 60]);

    $this->postJson("{$this->base}/snapshots", ['volume_id' => $volume, 'name' => 'one'])->assertCreated();
    $this->postJson("{$this->base}/snapshots", ['volume_id' => $volume, 'name' => 'two'])->assertUnprocessable()
        ->assertJsonValidationErrors(['name' => "This would use 100 of your organization's 60 GB of snapshots."]);
});

it('follows the template: the SSH key by startup script, or a password set and resettable, and the right sign-in', function (): void {
    $image = Image::query()->where('name', 'Ubuntu 24.04 LTS')->sole();
    $image->forceFill(['ssh_key_method' => 'user_data', 'default_username' => 'ubuntu', 'login_port' => 2222])->save();

    $id = $this->postJson("{$this->base}/virtual-machines", order(['name' => 'by-script', 'public_ipv4' => false]))->assertCreated()
        ->assertJsonPath('data.image.access', ['protocol' => 'ssh', 'port' => 2222, 'username' => 'ubuntu', 'password' => false, 'password_reset' => false, 'ssh_key' => true, 'ssh_key_resettable' => false,
            'startup_script' => true, 'os_version' => '24.04 LTS'])->json('data.id');
    $vm = DB::table('sim_virtual_machines')->where('id', Machine::query()->findOrFail($id)->provider_vm_id)->first();
    expect($vm->ssh_public_key)->toBeNull()                       // not the cloud's key pair…
        ->and($vm->user_data)->toStartWith("#cloud-config\nusers:\n  - default\n  - name: \"ubuntu\"")->toContain(ED25519);   // …the startup script

    // A Linux template set to sign in with a password: no key needed, one shown once, and it can be reset.
    $image->forceFill(['ssh_key_method' => 'none', 'password_enabled' => true])->save();
    $this->postJson("{$this->base}/virtual-machines", order(['name' => 'with-key', 'public_ipv4' => false]))->assertUnprocessable()
        ->assertJsonValidationErrors(['ssh_key_id' => 'signs in with a password']);
    $made = $this->postJson("{$this->base}/virtual-machines", order(['name' => 'by-password', 'public_ipv4' => false, 'ssh_key_id' => null]))->assertCreated();
    expect($made->json('data.initial_password'))->toBeString()->toHaveLength(20);
    $this->travel(9)->seconds();
    $this->getJson("{$this->base}/virtual-machines/{$made->json('data.id')}");
    $this->postJson("{$this->base}/virtual-machines/{$made->json('data.id')}/stop")->assertOk();
    $this->travel(9)->seconds();
    $this->getJson("{$this->base}/virtual-machines/{$made->json('data.id')}");
    $this->postJson("{$this->base}/virtual-machines/{$made->json('data.id')}/reset-password")->assertOk();
});

it('combines startup parts into one multipart document when there are several', function (): void {
    expect(UserData::combine([null, '']))->toBeNull()
        ->and(UserData::combine(["#!/bin/sh\necho hi"]))->toBe("#!/bin/sh\necho hi");
    $both = UserData::combine([UserData::sshKey('root', ED25519), "#!/bin/bash\ncurl -o latest -L https://example.test/install.sh"]);
    expect($both)->toStartWith('Content-Type: multipart/mixed; boundary=')
        ->toContain('Content-Type: text/cloud-config; charset="utf-8"')->toContain('Content-Type: text/x-shellscript; charset="utf-8"')
        ->toContain('disable_root: false')->toContain(ED25519)->toEndWith("--\n");
});

/** A marketplace app on Ubuntu, with its first script version. */
function marketplaceApp(array $overrides = []): App
{
    $app = App::query()->create([...['slug' => 'wordpress', 'name' => 'WordPress', 'summary' => 'Blog and website builder', 'category' => 'cms',
        'min_vcpus' => 1, 'min_memory_mb' => 1024, 'needs_public_ip' => true, 'ports' => [['port' => 443, 'protocol' => 'tcp', 'purpose' => 'HTTPS']],
        'install_minutes' => 10, 'after_install' => 'Open https://{{public_ip}}/wp-admin and sign in; SSH as {{username}}.', 'is_enabled' => true], ...$overrides]);
    $apps = app(Apps::class);
    $apps->setImages($app, ['Ubuntu 24.04 LTS']);
    $apps->saveScript($app, "#!/bin/bash\necho {{machine_name}} > /etc/motd\napt-get install -y wordpress", 'Ops');

    return $app;
}

it('installs a marketplace app at first boot: its script filled in and sent as user data, the machine keeping its version', function (): void {
    $app = marketplaceApp();
    $this->getJson("{$this->base}/marketplace/apps")->assertOk()->assertJsonPath('data.0.slug', 'wordpress')->assertJsonPath('data.0.images', ['Ubuntu 24.04 LTS'])
        ->assertJsonPath('data.0.requirements', ['vcpus' => 1, 'memory_mb' => 1024, 'disk_gb' => null, 'public_ip' => true]);
    $this->getJson("{$this->base}/marketplace/apps/wordpress")->assertOk()->assertJsonPath('data.after_install', 'Open https://{{public_ip}}/wp-admin and sign in; SSH as {{username}}.');

    $id = $this->postJson("{$this->base}/virtual-machines", order(['name' => 'blog-01', 'app_id' => $app->id]))->assertCreated()->json('data.id');
    $machine = Machine::query()->findOrFail($id);
    expect($machine->marketplace_app_id)->toBe($app->id)->and($machine->marketplace_app_version)->toBe(1)
        ->and(DB::table('sim_virtual_machines')->where('id', $machine->provider_vm_id)->value('user_data'))->toBe("#!/bin/bash\necho blog-01 > /etc/motd\napt-get install -y wordpress");

    $this->travel(9)->seconds();
    $this->getJson("{$this->base}/virtual-machines/{$id}")->assertOk();
    $this->travel(9)->seconds();   // its public IP
    $shown = $this->getJson("{$this->base}/virtual-machines/{$id}")->assertOk()->json('data.app');
    expect($shown)->toMatchArray(['slug' => 'wordpress', 'version' => 1, 'installing' => true])
        ->and($shown['after_install'])->toBe('Open https://'.Machine::query()->findOrFail($id)->public_ip.'/wp-admin and sign in; SSH as root.');
    $this->travel(11)->minutes();
    $this->getJson("{$this->base}/virtual-machines/{$id}")->assertJsonPath('data.app.installing', false);
    expect($this->getJson("{$this->base}/virtual-machines")->json('data.0.app'))->toBe(['id' => $app->id]);   // lists: just which app

    // A new script is a new version for new machines; the machine keeps the one it got. Saving the same script again changes nothing.
    app(Apps::class)->saveScript($app, "#!/bin/bash\necho v2", 'Ops');
    app(Apps::class)->saveScript($app, "#!/bin/bash\necho v2", 'Ops');
    expect($app->versions()->count())->toBe(2)->and($machine->refresh()->marketplace_app_version)->toBe(1);
});

it('refuses an app on a machine that does not meet it, and sends the SSH key and the app as one multipart script', function (): void {
    $app = marketplaceApp(['min_memory_mb' => 1024 * 64]);
    $this->postJson("{$this->base}/virtual-machines", order(['name' => 'blog-01', 'app_id' => $app->id]))->assertUnprocessable()
        ->assertJsonValidationErrors(['app_id' => 'WordPress needs at least 64 GB of memory.']);
    $app->forceFill(['min_memory_mb' => null])->save();
    $this->postJson("{$this->base}/virtual-machines", order(['name' => 'blog-01', 'app_id' => $app->id, 'public_ipv4' => false]))->assertUnprocessable()
        ->assertJsonValidationErrors(['app_id' => 'WordPress needs a public IPv4 address.']);
    $debian = Image::query()->where('name', 'Debian 12')->sole();
    if ($debian !== null) {
        $this->postJson("{$this->base}/virtual-machines", order(['name' => 'blog-01', 'app_id' => $app->id, 'image_id' => $debian->id]))->assertUnprocessable()
            ->assertJsonValidationErrors(['app_id' => 'WordPress runs on Ubuntu 24.04 LTS.']);
    }
    $app->forceFill(['is_enabled' => false])->save();
    $this->postJson("{$this->base}/virtual-machines", order(['name' => 'blog-01', 'app_id' => $app->id]))->assertUnprocessable()->assertJsonValidationErrors('app_id');
    $this->getJson("{$this->base}/marketplace/apps")->assertJsonPath('data', []);

    $app->forceFill(['is_enabled' => true])->save();
    Image::query()->where('name', 'Ubuntu 24.04 LTS')->update(['ssh_key_method' => 'user_data']);
    $id = $this->postJson("{$this->base}/virtual-machines", order(['name' => 'blog-02', 'app_id' => $app->id]))->assertCreated()->json('data.id');
    $data = DB::table('sim_virtual_machines')->where('id', Machine::query()->findOrFail($id)->provider_vm_id)->value('user_data');
    expect($data)->toStartWith('Content-Type: multipart/mixed')->toContain('text/cloud-config')->toContain(ED25519)->toContain('echo blog-02 > /etc/motd');
});

/** A machine add-on priced in CloudBill (docs/ADDONS.md): hourly, with a monthly term. */
function addon(string $code, string $delivery = 'automatic', string $per = 'machine', ?string $os = null): Extra
{
    test()->rates += ["cloud.addon.{$code}|" => '2.00', "cloud.addon.{$code}|monthly" => '1200.00'];

    return Extra::query()->create(['code' => $code, 'kind' => 'addon', 'name' => ucfirst(str_replace('_', ' ', $code)), 'quantity_basis' => $per, 'delivery' => $delivery, 'os_family' => $os,
        'cloudbill_offering' => "cloud.addon.{$code}", 'cloudbill_charge_type' => 'usage', 'cloudbill_meter' => 'addon.hours', 'price_unit' => 'hour',
        'term_offering' => "cloud.addon.{$code}", 'is_enabled' => true]);
}

/** @return list<Request> the CloudBill calls about add-ons */
function addonCalls(): array
{
    return array_values(array_filter(test()->sent, fn (Request $r) => preg_match('#/resource(s|-events)$#', (string) parse_url($r->url(), PHP_URL_PATH)) === 1
        && ($r['external_resource_type'] ?? null) === 'service.addon'));
}

it('sells add-ons with a machine, lists them in the catalog, and bills each from when the machine runs until it is gone', function (): void {
    addon('monitoring');
    addon('managed_backup', per: 'gb');
    addon('windows_hardening', os: 'windows');
    $catalog = $this->getJson("{$this->base}/catalog")->assertOk()->json('data.addons');
    expect(collect($catalog)->pluck('code')->all())->toBe(['managed_backup', 'monitoring', 'windows_hardening'])
        ->and($catalog[1]['prices']['hourly']['amount']['amount'])->toBe('2.00')->and($catalog[1]['prices']['monthly']['amount']['amount'])->toBe('1200.00');

    // Checked on order: what is offered, and for this OS.
    $this->postJson("{$this->base}/virtual-machines", order(['addons' => ['nope']]))->assertUnprocessable()->assertJsonValidationErrors('addons');
    $this->postJson("{$this->base}/virtual-machines", order(['addons' => ['windows_hardening']]))->assertUnprocessable()
        ->assertJsonPath('errors.addons.0', 'Windows hardening is only for Windows machines.');

    // The estimate counts them: 1.50 + 0.41 + 0.80 (network) + 2.00 + 2.00 × 40 GB, an hour, × 730.
    $estimate = $this->postJson("{$this->base}/virtual-machines/estimate", ['size_id' => order()['size_id'], 'image_id' => order()['image_id'], 'public_ipv4' => true,
        'addons' => ['monitoring']])->assertOk()->json('data.total.amount');
    $without = $this->postJson("{$this->base}/virtual-machines/estimate", ['size_id' => order()['size_id'], 'image_id' => order()['image_id'], 'public_ipv4' => true])->json('data.total.amount');
    expect(bcsub($estimate, $without, 2))->toBe('1460.00');

    $id = $this->postJson("{$this->base}/virtual-machines", order(['addons' => ['monitoring', 'managed_backup']]))->assertCreated()->json('data.id');
    $shown = $this->getJson("{$this->base}/virtual-machines/{$id}")->assertOk()->json('data.addons');
    expect(collect($shown)->pluck('status', 'code')->all())->toBe(['monitoring' => 'active', 'managed_backup' => 'active'])
        ->and(addonCalls())->toBe([]);   // nothing billed while it is built

    $this->travel(9)->seconds();
    $this->getJson("{$this->base}/virtual-machines/{$id}")->assertJsonPath('data.status', 'running');
    $registered = collect(addonCalls())->keyBy(fn (Request $r) => $r['metadata']['addon']);
    expect($registered)->toHaveCount(2)
        ->and($registered['monitoring']['offering_reference'])->toBe('cloud.addon.monitoring')->and($registered['monitoring']['quantity'])->toBe('1')
        ->and($registered['managed_backup']['quantity'])->toBe('40')   // per GB of the starter's 40 GB disk
        ->and($registered['monitoring']['display_name'])->toBe('web-prod-01 Monitoring');

    // Removed: its billing ends now; the other stays until the machine is destroyed.
    $monitoring = MachineAddon::query()->where('machine_id', $id)->whereHas('extra', fn ($q) => $q->where('code', 'monitoring'))->sole();
    // Billing pages file an add-on under its machine, and an account service as a service of its own.
    expect(Spend::owner('service.addon', $monitoring->id))->toBe(['machine', $id, "addon:{$monitoring->id}"])
        ->and(Spend::owner('service.addon', $monitoring->id, inMachine: false))->toBe(['addon', $monitoring->id, 'addon'])
        ->and(Spend::owner('service.account', 'sub-1'))->toBe(['service', 'sub-1', 'service']);
    $this->deleteJson("{$this->base}/virtual-machines/{$id}/addons/{$monitoring->id}")->assertOk()->assertJsonPath('data.status', 'removed');
    expect(collect(addonCalls())->last()['type'])->toBe('terminated')->and(collect(addonCalls())->last()['external_resource_id'])->toBe($monitoring->id);
    $row = collect($this->getJson("{$this->base}/subscriptions")->assertOk()->json('data'))->firstWhere('kind', 'addon');
    expect($row)->toMatchArray(['name' => 'Managed backup', 'machine_id' => $id, 'details' => ['On web-prod-01'], 'billing' => 'monthly']);
    $this->postJson("{$this->base}/virtual-machines/{$id}/addons", ['code' => 'managed_backup'])->assertUnprocessable()
        ->assertJsonPath('errors.code.0', 'web-prod-01 already has Managed backup.');

    $this->deleteJson("{$this->base}/virtual-machines/{$id}", ['confirm_name' => 'web-prod-01'])->assertOk();
    $this->travel(9)->seconds();
    $this->getJson("{$this->base}/virtual-machines/{$id}")->assertJsonPath('data.status', 'destroyed');
    $terminated = collect(addonCalls())->filter(fn (Request $r) => ($r['type'] ?? null) === 'terminated');
    expect($terminated)->toHaveCount(2)->and(MachineAddon::query()->where('machine_id', $id)->pluck('status')->sort()->values()->all())->toBe(['removed', 'removed']);
    $this->artisan('platform:machines:sync')->assertSuccessful();
    expect(collect(addonCalls())->filter(fn (Request $r) => ($r['type'] ?? null) === 'terminated'))->toHaveCount(2);   // exactly once each
});

it('waits for staff to set up an add-on, billing it only from then, and tells the customer', function (): void {
    addon('managed_os', 'staff');
    $id = runningMachine();
    $addon = $this->postJson("{$this->base}/virtual-machines/{$id}/addons", ['code' => 'managed_os'])->assertCreated()->assertJsonPath('data.status', 'pending')->json('data');
    $this->artisan('platform:machines:sync')->assertSuccessful();
    expect(addonCalls())->toBe([]);

    $this->travel(2)->hours();
    app(MachineAddons::class)->deliver(MachineAddon::query()->findOrFail($addon['id']), 'Asha (support)', 'Patching runs on Sundays at 02:00.');
    $registered = addonCalls();
    expect($registered)->toHaveCount(1)->and(CarbonImmutable::parse($registered[0]['started_at'])->diffInMinutes(now()))->toBeLessThan(1)
        ->and($this->owner->notifications()->get()->pluck('data.title')->all())->toContain('Managed os is set up on web-prod-01');
    $this->getJson("{$this->base}/virtual-machines/{$id}")->assertJsonPath('data.addons.0.status', 'active')->assertJsonPath('data.addons.0.note', 'Patching runs on Sundays at 02:00.');

    // One staff can't set up: cancelled, never billed, and the customer hears why.
    addon('migration_help', 'staff');
    $second = $this->postJson("{$this->base}/virtual-machines/{$id}/addons", ['code' => 'migration_help'])->assertCreated()->json('data.id');
    app(MachineAddons::class)->decline(MachineAddon::query()->findOrFail($second), 'Asha (support)', 'Not available for this OS yet.');
    expect(addonCalls())->toHaveCount(1)->and(MachineAddon::query()->find($second)->status)->toBe('cancelled');

    // Billing-only members can't add or remove add-ons.
    $viewer = User::factory()->create();
    Member::query()->create(['organization_id' => $this->org, 'user_id' => $viewer->id, 'role' => 'billing']);
    $this->actingAs($viewer)->postJson("{$this->base}/virtual-machines/{$id}/addons", ['code' => 'managed_os'])->assertForbidden();
});

it('moves add-ons along when the machine changes billing cycle or size', function (): void {
    addon('cpanel_licence', per: 'vcpu');
    $id = runningMachine();
    $this->postJson("{$this->base}/virtual-machines/{$id}/addons", ['code' => 'cpanel_licence'])->assertCreated();
    expect(addonCalls()[0]['quantity'])->toBe('1');   // the starter's one vCPU

    $this->postJson("{$this->base}/virtual-machines/{$id}/billing", ['billing_cycle' => 'monthly'])->assertOk();
    $change = collect(addonCalls())->last();
    expect($change['type'])->toBe('updated')->and($change->data())->not->toHaveKey('changes')->and($change['billing_cycle'])->toBe('monthly')
        ->and($change['event_id'])->toStartWith('billing:addon:');
    expect(MachineAddon::query()->where('machine_id', $id)->sole()->price_reference['offering'])->toBe('cloud.addon.cpanel_licence');
});

/** An account service priced in CloudBill (docs/ADDONS.md §2): monthly and yearly. */
function accountService(string $code, string $monthly, string $delivery = 'automatic', ?string $group = null): Extra
{
    test()->rates += ["cloud.service.{$code}|monthly" => $monthly, "cloud.service.{$code}|annual" => bcmul($monthly, '10', 2)];

    return Extra::query()->create(['code' => $code, 'kind' => 'service', 'name' => ucfirst(str_replace('_', ' ', $code)), 'quantity_basis' => 'machine', 'delivery' => $delivery,
        'service_group' => $group, 'term_offering' => "service.{$code}", 'is_enabled' => true]);
}

/** @return list<Request> the CloudBill calls about account services */
function serviceCalls(): array
{
    return array_values(array_filter(test()->sent, fn (Request $r) => preg_match('#/resource(s|-events)$#', (string) parse_url($r->url(), PHP_URL_PATH)) === 1
        && ($r['external_resource_type'] ?? null) === 'service.account'));
}

it('sells account services monthly or yearly, one support plan at a time, billed from when they work', function (): void {
    accountService('business_support', '2999.00', group: 'support');
    accountService('premium_support', '9999.00', group: 'support');
    accountService('account_manager', '4999.00', 'staff');
    $this->wallet = '200000.00';   // a year of premium support is charged upfront
    $services = $this->getJson("{$this->base}/catalog")->assertOk()->json('data.services');
    expect(collect($services)->pluck('code')->all())->toBe(['account_manager', 'business_support', 'premium_support'])
        ->and($services[1]['prices']['monthly']['amount']['amount'])->toBe('2999.00')->and($services[1]['prices']['annual']['amount']['amount'])->toBe('29990.00')
        ->and($services[1])->not->toHaveKey('prices.hourly');

    $business = $this->postJson("{$this->base}/marketplace/services", ['code' => 'business_support', 'billing_cycle' => 'monthly'])->assertCreated()
        ->assertJsonPath('data.status', 'active')->json('data');
    $registered = serviceCalls();
    expect($registered)->toHaveCount(1)->and($registered[0]['offering_reference'])->toBe('cloud.service.business_support')->and($registered[0]['billing_cycle'])->toBe('monthly')
        ->and($registered[0]['external_resource_id'])->toBe($business['id']);
    $this->postJson("{$this->base}/marketplace/services", ['code' => 'business_support', 'billing_cycle' => 'annual'])->assertUnprocessable()
        ->assertJsonPath('errors.code.0', 'You already have Business support.');

    // Another support plan replaces it: the old one ends now (CloudBill credits the rest), the new one starts.
    $this->postJson("{$this->base}/marketplace/services", ['code' => 'premium_support', 'billing_cycle' => 'annual'])->assertCreated();
    expect(collect(serviceCalls())->map(fn (Request $r) => ($r['type'] ?? 'registered').':'.$r['external_resource_id'])->slice(1)->values()->all())
        ->toBe(["terminated:{$business['id']}", 'registered:'.collect($this->getJson("{$this->base}/marketplace/services")->json('data'))->firstWhere('code', 'premium_support')['id']]);
    $list = collect($this->getJson("{$this->base}/marketplace/services")->assertOk()->json('data'));
    expect($list->pluck('status', 'code')->all())->toBe(['premium_support' => 'active', 'business_support' => 'ended']);

    // Set up by staff: billed only once it is ready; the customer hears about it.
    $manager = $this->postJson("{$this->base}/marketplace/services", ['code' => 'account_manager', 'billing_cycle' => 'monthly'])->assertCreated()->assertJsonPath('data.status', 'pending')->json('data');
    $this->artisan('platform:services:sync')->assertSuccessful();
    expect(serviceCalls())->toHaveCount(3);
    app(AccountServices::class)->deliver(ServiceSubscription::query()->findOrFail($manager['id']), 'Asha (support)', 'Ravi is your account manager.');
    expect(serviceCalls())->toHaveCount(4)->and($this->owner->notifications()->get()->pluck('data.title')->all())->toContain('Account manager is ready');

    // Everything bought shows on Subscriptions, each a line of its own.
    $subscriptions = collect($this->getJson("{$this->base}/subscriptions")->assertOk()->json('data'));
    expect($subscriptions->where('kind', 'service')->whereNull('ended_at')->pluck('name')->sort()->values()->all())->toBe(['Account manager', 'Premium support'])
        ->and($subscriptions->where('kind', 'service')->whereNotNull('ended_at')->pluck('name')->all())->toBe(['Business support'])
        ->and($subscriptions->firstWhere('name', 'Premium support')['details'])->toBe(['Support plan']);

    // Cancelled: billing ends now; closing the organization ends what is left.
    $this->deleteJson("{$this->base}/marketplace/services/{$manager['id']}")->assertOk()->assertJsonPath('data.status', 'ended');
    app(AccountServices::class)->endAll($this->org);
    expect(collect(serviceCalls())->filter(fn (Request $r) => ($r['type'] ?? null) === 'terminated'))->toHaveCount(3)
        ->and(ServiceSubscription::query()->whereIn('status', ['pending', 'active'])->count())->toBe(0);
});

it('charges an account service upfront from a prepaid wallet, and keeps it to those who manage billing', function (): void {
    accountService('premium_support', '9999.00', group: 'support');
    $this->wallet = '500.00';
    $this->postJson("{$this->base}/marketplace/services", ['code' => 'premium_support', 'billing_cycle' => 'monthly'])->assertUnprocessable()->assertJsonValidationErrors('billing_cycle');
    $this->postJson("{$this->base}/marketplace/services", ['code' => 'nope', 'billing_cycle' => 'monthly'])->assertUnprocessable()->assertJsonValidationErrors('code');
    expect(serviceCalls())->toBe([]);

    $member = User::factory()->create();
    Member::query()->create(['organization_id' => $this->org, 'user_id' => $member->id, 'role' => 'member']);
    $this->actingAs($member)->postJson("{$this->base}/marketplace/services", ['code' => 'premium_support', 'billing_cycle' => 'monthly'])->assertForbidden();
});

it('takes one-time orders, charges them once when staff mark them done, and never when cancelled', function (): void {
    $this->rates['cloud.service.migration|'] = '4999.00';
    Extra::query()->create(['code' => 'migration', 'kind' => 'one_time', 'name' => 'Server migration', 'quantity_basis' => 'machine', 'delivery' => 'staff',
        'cloudbill_offering' => 'cloud.service.migration', 'cloudbill_charge_type' => 'one_time', 'price_unit' => 'once', 'is_enabled' => true]);
    expect($this->getJson("{$this->base}/catalog")->json('data.one_time.0'))->toMatchArray(['code' => 'migration', 'name' => 'Server migration'])
        ->and($this->getJson("{$this->base}/catalog")->json('data.one_time.0.price.amount.amount'))->toBe('4999.00');
    $charges = fn () => array_values(array_filter($this->sent, fn (Request $r) => str_ends_with($r->url(), '/charges')));

    // A prepaid wallet must cover it (charged once the work is done).
    $this->wallet = '9000.00';
    $this->postJson("{$this->base}/marketplace/orders", ['code' => 'migration', 'quantity' => 2])->assertUnprocessable()->assertJsonValidationErrors('quantity');
    $order = $this->postJson("{$this->base}/marketplace/orders", ['code' => 'migration', 'quantity' => 1, 'details' => 'Two WordPress sites from shared hosting.'])
        ->assertCreated()->assertJsonPath('data.status', 'requested')->json('data');
    expect($charges())->toBe([]);

    // Done by staff: charged once, with the order as its reference; a retry by the sync changes nothing.
    $done = app(OneTimeServices::class)->done(ServiceOrder::query()->findOrFail($order['id']), 'Asha (support)', 'Both sites are live on web-01.');
    expect($charges())->toHaveCount(1)->and($charges()[0]['offering'])->toBe('cloud.service.migration')->and($charges()[0]['quantity'])->toBe('1')
        ->and($charges()[0]['external_reference'])->toBe("service-order:{$order['id']}")->and($charges()[0]->header('Idempotency-Key')[0])->toBe("charge:service-order:{$order['id']}")
        ->and($done->charged_at)->not->toBeNull()->and($this->owner->notifications()->get()->pluck('data.title')->all())->toContain('Server migration is done');
    $this->artisan('platform:services:sync')->assertSuccessful();
    expect($charges())->toHaveCount(1);

    // CloudBill down when staff finish: the sync charges it later, with the same reference.
    $second = $this->postJson("{$this->base}/marketplace/orders", ['code' => 'migration'])->assertCreated()->json('data');
    $this->cloudBillDown = true;
    app(OneTimeServices::class)->done(ServiceOrder::query()->findOrFail($second['id']), 'Asha (support)', null);
    $this->cloudBillDown = false;
    $this->artisan('platform:services:sync')->assertSuccessful();
    expect(collect($charges())->pluck('external_reference')->all())->toBe(["service-order:{$order['id']}", "service-order:{$second['id']}"]);

    // Cancelled before the work: never charged; a done order can't be cancelled.
    $third = $this->postJson("{$this->base}/marketplace/orders", ['code' => 'migration'])->assertCreated()->json('data');
    $this->deleteJson("{$this->base}/marketplace/orders/{$third['id']}")->assertOk()->assertJsonPath('data.status', 'cancelled');
    $this->deleteJson("{$this->base}/marketplace/orders/{$order['id']}")->assertUnprocessable();
    expect($charges())->toHaveCount(2)
        ->and(collect($this->getJson("{$this->base}/marketplace/orders")->assertOk()->json('data'))->pluck('status')->all())->toBe(['cancelled', 'done', 'done']);
});

/** A custom plan (docs/CUSTOM_COMPUTE.md) in Mumbai on a custom compute offering, priced per vCPU and per GB of memory. */
function customPlan(object $test): Size
{
    $plan = Size::query()->create(['tier_id' => PlanTier::query()->value('id'), 'code' => 'custom', 'name' => 'Custom', 'cpu' => 1, 'memory_mb' => 1024, 'disk_gb' => 0, 'sort' => 9,
        'is_enabled' => true, 'is_custom' => true, 'min_cpu' => 1, 'max_cpu' => 16, 'min_memory_gb' => 1, 'max_memory_gb' => 64, 'min_memory_per_cpu_gb' => 1, 'max_memory_per_cpu_gb' => 8]);
    ProductOffering::query()->create(['product_type' => ProductOffering::PLAN, 'product_id' => $plan->id, 'region_id' => Region::query()->where('code', 'in-mum-1')->value('id'),
        'offering_id' => DB::table('sim_compute_offerings')->where('disk_gb', 0)->value('id'), 'details' => ['name' => 'Custom offering', 'custom' => true]]);   // like CloudStack's: no disk of its own
    $test->rates += ['cloud.compute.plan.custom.vcpu|' => '0.55', 'cloud.compute.plan.custom.vcpu|monthly' => '349.00',
        'cloud.compute.plan.custom.memory|' => '0.25', 'cloud.compute.plan.custom.memory|monthly' => '149.00'];

    return $plan;
}

it('sells a custom plan per vCPU and per GB of memory, billed as two parts that follow billing changes and resizes', function (): void {
    $plan = customPlan($this);
    diskSeparateSizes($this);
    $listed = collect($this->getJson("{$this->base}/catalog")->json('data.sizes'))->firstWhere('code', 'custom');
    expect($listed['custom'])->toMatchArray(['min_cpu' => 1, 'max_cpu' => 16, 'min_memory_gb' => 1, 'max_memory_gb' => 64, 'max_memory_per_cpu_gb' => 8])
        ->and($listed['prices']['hourly']['amount']['amount'])->toBe('0.55')->and($listed['custom']['memory_prices']['hourly']['amount']['amount'])->toBe('0.25')
        ->and($listed['prices']['annual'])->toBeNull();   // not priced yearly: not sold yearly

    // The choice: required, and within the limits.
    $base = order(['size_id' => $plan->id, 'boot_disk_gb' => 20, 'public_ipv4' => false]);
    $this->postJson("{$this->base}/virtual-machines", $base)->assertUnprocessable()->assertJsonValidationErrors('cpu');   // (the limits: CatalogPublisherTest)
    $this->postJson("{$this->base}/virtual-machines", [...$base, 'cpu' => 2, 'memory_gb' => 32])->assertUnprocessable()->assertJsonValidationErrors(['memory_gb' => 'per vCPU']);
    $this->postJson("{$this->base}/virtual-machines/estimate", ['size_id' => $plan->id, 'cpu' => 4, 'memory_gb' => 8, 'public_ipv4' => false])->assertOk()
        ->assertJsonPath('data.total.amount', bcadd(bcmul('2.20', '730', 2), bcmul('2.00', '730', 2), 2));   // fake CloudBill: (4 × 0.55 + 8 × 0.25) for 730 h

    $machine = $this->postJson("{$this->base}/virtual-machines", [...$base, 'cpu' => 4, 'memory_gb' => 8])->assertCreated()
        ->assertJsonPath('data.size.cpu', 4)->assertJsonPath('data.size.memory_mb', 8192)->assertJsonPath('data.size.custom', true)->json('data');
    $this->travel(9)->seconds();
    $this->getJson("{$this->base}/virtual-machines/{$machine['id']}")->assertJsonPath('data.status', 'running')->assertJsonPath('data.price.amount.amount', '4.20');
    $registered = collect($this->sent)->filter(fn (Request $r) => str_ends_with($r->url(), '/resources') && $r['external_resource_id'] === $machine['id'])->keyBy(fn (Request $r) => $r['external_resource_type']);
    expect($registered['compute.instance']['offering_reference'])->toBe('cloud.compute.plan.custom.vcpu')->and($registered['compute.instance']['quantity'])->toBe('4')
        ->and($registered['compute.memory']['offering_reference'])->toBe('cloud.compute.plan.custom.memory')->and($registered['compute.memory']['quantity'])->toBe('8');
    $events = fn (string $type) => collect($this->sent)->filter(fn (Request $r) => str_ends_with($r->url(), '/resource-events') && $r['external_resource_id'] === $machine['id'] && $r['external_resource_type'] === $type)->values();

    // Monthly and back: both parts move.
    $this->postJson("{$this->base}/virtual-machines/{$machine['id']}/billing", ['billing_cycle' => 'monthly'])->assertOk();
    expect($events('compute.instance')->last()['billing_cycle'])->toBe('monthly')->and($events('compute.memory')->last()['billing_cycle'])->toBe('monthly');
    $this->postJson("{$this->base}/virtual-machines/{$machine['id']}/billing", ['billing_cycle' => 'hourly'])->assertOk();
    expect($events('compute.instance')->last()['billing_cycle'])->toBe('hourly')->and($events('compute.memory')->last()['billing_cycle'])->toBe('hourly');

    // Resized (stopped) to 8 vCPU and 16 GB: the quantities change; then to a fixed plan: the memory part ends.
    $this->travel(1)->minutes();   // past the actions' rate limit (10 a minute)
    $this->postJson("{$this->base}/virtual-machines/{$machine['id']}/stop")->assertOk();
    $this->travel(9)->seconds();
    $this->postJson("{$this->base}/virtual-machines/{$machine['id']}/resize", ['size_id' => $plan->id, 'cpu' => 8, 'memory_gb' => 128])->assertUnprocessable()->assertJsonValidationErrors('memory_gb');
    $this->postJson("{$this->base}/virtual-machines/{$machine['id']}/resize", ['size_id' => $plan->id, 'cpu' => 8, 'memory_gb' => 16])->assertOk()->assertJsonPath('data.status', 'resizing');
    $this->travel(9)->seconds();
    $this->getJson("{$this->base}/virtual-machines/{$machine['id']}")->assertJsonPath('data.size.cpu', 8)->assertJsonPath('data.size.memory_mb', 16384);
    expect($events('compute.instance')->last()['changes'])->toBe(['quantity' => '8'])->and($events('compute.memory')->last()['changes'])->toBe(['quantity' => '16']);
    $this->postJson("{$this->base}/virtual-machines/{$machine['id']}/resize", ['size_id' => Size::query()->where('code', 'c2-4')->value('id')])->assertOk();
    $this->travel(9)->seconds();
    $this->getJson("{$this->base}/virtual-machines/{$machine['id']}")->assertJsonPath('data.size.code', 'c2-4')->assertJsonPath('data.size.cpu', 2)->assertJsonPath('data.size.custom', false);
    expect($events('compute.instance')->last()['changes'])->toBe(['offering_reference' => 'cloud.compute.plan.c2-4', 'quantity' => '1'])
        ->and($events('compute.memory')->last()['type'])->toBe('terminated')
        ->and(Machine::query()->find($machine['id'])->memory_price_reference)->toBeNull();
});

it('alerts when a metric stays above a threshold, once, and when it is back to normal (email and inbox)', function (): void {
    Notification::fake();
    $id = runningMachine();
    $reading = fn (int $minutesAgo, float $cpu) => DB::table('machine_metrics')->insert(['machine_id' => $id, 'sampled_at' => now()->subMinutes($minutesAgo),
        'cpu_percent' => $cpu, 'memory_used_mb' => 512, 'memory_total_mb' => 1024, 'disk_read_kb' => 0, 'disk_write_kb' => 0, 'net_in_kb' => 0, 'net_out_kb' => 0]);
    $alerts = "{$this->base}/virtual-machines/{$id}/alerts";

    $this->postJson($alerts, ['metric' => 'cpu', 'threshold' => 150, 'duration_minutes' => 10])->assertUnprocessable()->assertJsonValidationErrors(['threshold']);
    $this->postJson($alerts, ['metric' => 'cpu', 'threshold' => 80, 'duration_minutes' => 7])->assertUnprocessable()->assertJsonValidationErrors(['duration_minutes']);
    $rule = $this->postJson($alerts, ['metric' => 'cpu', 'threshold' => 80, 'duration_minutes' => 10])->assertCreated()
        ->assertJsonPath('data.description', 'CPU above 80 % for 10 minutes')->assertJsonPath('data.state', 'ok')->json('data');

    // One reading above: not for long enough yet. Two (10 minutes): fires, once.
    $reading(4, 95);
    app(MachineAlerts::class)->evaluateAll();
    $this->getJson($alerts)->assertJsonPath('data.0.state', 'ok');
    $reading(9, 91);
    app(MachineAlerts::class)->evaluateAll();
    app(MachineAlerts::class)->evaluateAll();
    $this->getJson($alerts)->assertJsonPath('data.0.state', 'firing')->assertJsonCount(1, 'incidents')->assertJsonPath('incidents.0.peak', '95.00');
    expect(Notification::sent($this->owner, PortalMessage::class, fn (PortalMessage $m) => $m->template === 'machine.alert_firing'))->toHaveCount(1);   // once, not every check
    Notification::assertSentTo($this->owner, PortalMessage::class, fn (PortalMessage $m) => $m->template === 'machine.alert_firing' && $m->vars['value'] === '95 %');

    // Back below: resolved, with a recovery notice.
    $reading(0, 30);
    app(MachineAlerts::class)->evaluateAll();
    $this->getJson($alerts)->assertJsonPath('data.0.state', 'ok')->assertJsonPath('incidents.0.resolution', 'recovered');
    Notification::assertSentTo($this->owner, PortalMessage::class, fn (PortalMessage $m) => $m->template === 'machine.alert_resolved' && $m->vars['value'] === '30 %');

    $this->putJson("{$alerts}/{$rule['id']}", ['metric' => 'memory', 'threshold' => 90, 'duration_minutes' => 15])->assertOk()->assertJsonPath('data.description', 'Memory above 90 % for 15 minutes');
    $this->deleteJson("{$alerts}/{$rule['id']}")->assertNoContent();
    $this->getJson($alerts)->assertJsonCount(0, 'data');
});

it('runs an autoscale group on a chosen load balancer: the minimum at once; members follow the cloud and are billed; changed, paused, deleted (docs/MACHINE_AUTOSCALING.md)', function (): void {
    $a = $this->postJson("{$this->base}/virtual-machines", order(['public_ipv4' => false]))->assertCreated()->json('data');
    $this->travel(9)->seconds();
    $this->getJson("{$this->base}/virtual-machines/{$a['id']}")->assertJsonPath('data.status', 'running');
    $network = $a['network']['id'];
    $ip = $this->postJson("{$this->base}/networks/{$network}/public-ips")->assertCreated()->json('data.id');
    $this->travel(9)->seconds();
    $this->getJson("{$this->base}/public-ips/{$ip}")->assertJsonPath('data.status', 'ready');
    DB::table('cloud_services')->where('key', 'load_balancers')->update(['is_enabled' => true]);
    $lb = $this->postJson("{$this->base}/public-ips/{$ip}/load-balancers", ['name' => 'web', 'public_port' => 80, 'private_port' => 8080, 'virtual_machine_ids' => []])
        ->assertCreated()->json('data.id');   // no machines: for a group
    $this->travel(9)->seconds();
    $this->getJson("{$this->base}/public-ips/{$ip}")->assertJsonPath('data.load_balancers.0.status', 'active');
    foreach (['compute.machines' => 6, 'compute.vcpus' => 40, 'compute.memory_gb' => 80] as $resource => $limit) {   // 1 machine + a group of up to 4 fits; up to 10 doesn't
        app(Quotas::class)->setOverride($this->org, $resource, null, $limit);
    }

    $options = $this->getJson("{$this->base}/autoscale-groups/options")->assertOk()->json('data');
    $net = collect($options['networks'])->firstWhere('id', $network);
    expect($net['load_balancers'][0]['id'] ?? null)->toBe($lb)->and($net['load_balancers'][0]['private_port'])->toBe(8080)
        ->and(collect($net['counters'])->pluck('id'))->toContain('sim-cpu', 'sim-lb');
    $mumbai = Region::query()->where('code', 'in-mum-1')->sole();
    $policy = fn (string $action, string $name, string $op, int $threshold, string $counter = 'sim-cpu') => ['action' => $action, 'name' => $name, 'duration_seconds' => 120, 'quiet_seconds' => 300,
        'conditions' => [['counter_id' => $counter, 'operator' => $op, 'threshold' => $threshold]]];
    $body = ['name' => 'web-asg', 'region_id' => $mumbai->id, 'network_id' => $network, 'load_balancer_id' => $lb,
        'size_id' => Size::query()->where('code', 'starter')->value('id'), 'image_id' => Image::query()->where('name', 'Ubuntu 24.04 LTS')->value('id'), 'ssh_key_ids' => [$this->key],
        'user_data' => "#cloud-config\npackages: [nginx]", 'expunge_grace_seconds' => 30, 'min_members' => 2, 'max_members' => 4, 'interval_seconds' => 30,
        'policies' => [$policy('ScaleUp', 'cpu-high', 'GT', 70), $policy('ScaleUp', 'busy', 'GE', 200, 'sim-lb'), $policy('ScaleDown', 'idle', 'LT', 30)]];
    $this->postJson("{$this->base}/autoscale-groups", [...$body, 'policies' => [$policy('ScaleUp', 'up', 'GT', 70)]])->assertUnprocessable()->assertJsonValidationErrors(['policies']);
    $this->postJson("{$this->base}/autoscale-groups", [...$body, 'policies' => [$policy('ScaleUp', 'up', 'GT', 70), $policy('ScaleDown', 'down', 'LT', 30, 'nope')]])
        ->assertUnprocessable()->assertJsonValidationErrors(['policies.1.conditions.0.counter_id']);
    $this->postJson("{$this->base}/autoscale-groups", [...$body, 'max_members' => 10])->assertUnprocessable()->assertJsonValidationErrors(['max_members' => '11 of your organization']);   // counted at its maximum
    $group = $this->postJson("{$this->base}/autoscale-groups", $body)->assertCreated()->assertJsonPath('data.status', 'creating')
        ->assertJsonPath('data.load_balancer.private_port', 8080)->assertJsonPath('data.policies.1.conditions.0.counter_name', 'Load Balancer - average connections per vm')->json('data.id');
    $this->postJson("{$this->base}/autoscale-groups", [...$body, 'name' => 'web-asg-2'])->assertUnprocessable()->assertJsonValidationErrors(['load_balancer_id']);   // in use

    $this->artisan('platform:autoscale:sync')->assertSuccessful();
    $shown = $this->getJson("{$this->base}/autoscale-groups/{$group}")->assertJsonPath('data.status', 'active')->assertJsonPath('data.member_count', 2)->assertJsonPath('data.has_user_data', true)
        ->assertJsonPath('data.cost.per_machine_hour', '1.5')->assertJsonPath('data.cost.per_hour', '3')->assertJsonPath('data.cost.max_per_month', '4380.00')->json('data');   // ₹1.50 × 2; 4 × 730 h
    expect($shown['members'])->toHaveCount(2);
    expect($this->owner->notifications()->where('data->title', 'Autoscale group web-asg is ready')->count())->toBe(1);
    $cloudId = (string) AutoscaleGroup::query()->findOrFail($group)->provider_group_id;
    $sim = app(SimulatedCloudStack::class);
    expect($sim->autoscaleGroup($cloudId)?->policies)->toHaveCount(3);
    $memberEvents = function (string $kind) use ($group): array {   // CloudBill calls for this group's members: registered / terminated
        $ids = AutoscaleMember::query()->where('autoscale_group_id', $group)->pluck('id')->all();

        return array_values(array_filter($this->sent, fn (Request $r) => $r->method() === 'POST' && in_array($r['external_resource_id'] ?? null, $ids, true)
            && $r['external_resource_type'] === 'compute.instance' && str_starts_with((string) $r['event_id'], $kind)));
    };
    expect($memberEvents('registered'))->toHaveCount(2);   // each member as a machine on the plan, hourly
    expect($memberEvents('registered')[0]['offering_reference'])->toBe('cloud.compute.plan.starter')->and($memberEvents('registered')[0]['billing_cycle'])->toBe('hourly');

    $sim->simulateAutoscaleMembers($cloudId, 4);   // load: CloudStack adds two, later removes three
    $this->artisan('platform:autoscale:sync');
    $this->getJson("{$this->base}/autoscale-groups/{$group}")->assertJsonPath('data.member_count', 4);
    expect($memberEvents('registered'))->toHaveCount(4);
    $sim->simulateAutoscaleMembers($cloudId, 1);
    $this->artisan('platform:autoscale:sync');
    $shown = $this->getJson("{$this->base}/autoscale-groups/{$group}")->assertJsonPath('data.member_count', 2)->json('data');   // never below its minimum
    expect(collect($shown['members'])->where('state', 'Removed'))->toHaveCount(2)->and($memberEvents('terminated'))->toHaveCount(2);

    $this->putJson("{$this->base}/autoscale-groups/{$group}", ['min_members' => 1, 'max_members' => 3, 'interval_seconds' => 60,
        'policies' => [$policy('ScaleUp', 'mem', 'GT', 80, 'sim-memory'), $policy('ScaleDown', 'idle', 'LT', 20)]])->assertOk()->assertJsonPath('data.max_members', 3);
    $this->getJson("{$this->base}/autoscale-groups/{$group}")->assertJsonPath('data.status', 'active')->assertJsonPath('data.interval_seconds', 60)
        ->assertJsonPath('data.policies.0.conditions.0.counter_name', 'VM Memory - average percentage');
    expect($sim->autoscaleGroup($cloudId)?->policies)->toHaveCount(2);
    $this->postJson("{$this->base}/autoscale-groups/{$group}/pause")->assertOk();
    $this->getJson("{$this->base}/autoscale-groups/{$group}")->assertJsonPath('data.status', 'paused');
    $this->postJson("{$this->base}/autoscale-groups/{$group}/resume")->assertOk();

    $this->deleteJson("{$this->base}/autoscale-groups/{$group}", ['confirm_name' => 'nope'])->assertUnprocessable();
    $this->deleteJson("{$this->base}/autoscale-groups/{$group}", ['confirm_name' => 'web-asg'])->assertOk();
    $this->getJson("{$this->base}/autoscale-groups/{$group}")->assertJsonPath('data.status', 'deleted')->assertJsonPath('data.member_count', 0)
        ->assertJsonPath('data.load_balancer.status', 'active');   // the chosen load balancer stays
    expect(DB::table('sim_virtual_machines')->where('autoscale_group_id', $cloudId)->where('state', '!=', 'Destroyed')->count())->toBe(0);
    $this->artisan('platform:autoscale:sync');
    expect($memberEvents('terminated'))->toHaveCount(4)
        ->and(AutoscaleGroup::query()->findOrFail($group)->billing_ended_at)->not->toBeNull();
});
