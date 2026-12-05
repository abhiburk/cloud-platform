<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Http\Client\Request;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Modules\Billing\Application\Spend;
use Modules\Billing\Domain\BillingProfile;
use Modules\Catalog\Domain\CloudService;
use Modules\Catalog\Domain\CloudServiceCharge;
use Modules\Catalog\Domain\Extra;
use Modules\Catalog\Domain\ProductOffering;
use Modules\Catalog\Domain\Region;
use Modules\Catalog\Domain\Size;
use Modules\Infrastructure\Simulated\SimulatedCatalog;
use Modules\Infrastructure\Simulated\SimulatedCloudStack;
use Modules\Kubernetes\Application\KubernetesVersions;
use Modules\Kubernetes\Domain\KubernetesCluster;
use Modules\Kubernetes\Domain\KubernetesNode;
use Modules\Kubernetes\Domain\KubernetesVersion;
use Modules\Notifications\Messages\PortalMessage;
use Modules\Quotas\Application\Quotas;

/* Kubernetes step 3: creating, starting, stopping and deleting clusters through the API (docs/KUBERNETES.md). */

beforeEach(function (): void {
    config(['cloudbill.key' => 'cbk_test_key', 'infrastructure.simulated.job_seconds' => 8]);
    app()->forgetInstance(SimulatedCloudStack::class);
    $this->sent = [];
    $this->charges = [];
    fakeKubernetesCloudBill();
    app(SimulatedCatalog::class)->seed();
    importCatalog();
    Region::query()->update(['is_enabled' => true]);
    CloudService::query()->update(['is_enabled' => true]);
    app(KubernetesVersions::class)->syncAll();
    KubernetesVersion::query()->update(['is_enabled' => true]);
    $this->version = KubernetesVersion::query()->sole();
    $this->region = Region::query()->firstOrFail();
    $this->plan = Size::query()->where('cpu', '>=', 2)->where('memory_mb', '>=', 2048)->where('is_custom', false)->orderBy('cpu')->firstOrFail();
    $this->plan->update(['is_enabled' => true]);
    $this->owner = User::factory()->create()->fresh();
    $this->org = $this->actingAs($this->owner)->postJson('/api/v1/organizations', ['name' => 'Globex'])->json('data.id');
    BillingProfile::query()->create(['organization_id' => $this->org, 'setup_idempotency_key' => (string) Str::uuid(), 'currency' => 'INR', 'payment_model' => 'prepaid',
        'cloudbill_customer_id' => 'cus_1', 'cloudbill_billing_account_id' => 'ba_1', 'ready_for_service' => true, 'readiness_version' => 10]);
    $this->base = "/api/v1/organizations/{$this->org}/kubernetes";
    foreach (['compute.machines' => 50, 'compute.vcpus' => 200, 'compute.memory_gb' => 400] as $resource => $limit) {   // room for nodes (the starter tier allows 3 machines)
        app(Quotas::class)->setOverride($this->org, $resource, null, $limit);
    }
});

/** CloudBill for these tests: ready, every offering priced (₹1 per unit-hour, the cluster fee ₹5), registrations recorded in `$this->sent`. */
function fakeKubernetesCloudBill(): void
{
    Http::fake(function (Request $request) {
        $path = (string) parse_url($request->url(), PHP_URL_PATH);
        if (in_array($request->method(), ['POST', 'PATCH'], true) && preg_match('#/(resources|resource-events)$#', $path)) {
            test()->sent = [...test()->sent, $request->data()];
        }

        return match (true) {
            str_ends_with($path, '/readiness') => Http::response(['data' => ['billing_account_id' => 'ba_1', 'ready_for_service' => true, 'reason' => null]]),
            str_ends_with($path, '/pricing/quotes') => (function () use ($request) {
                [$lines, $total] = [[], '0'];
                foreach ($request['items'] as $i) {
                    $amount = bcmul($i['offering'] === 'cloud.kubernetes.cluster' ? '5' : '1', $i['quantity'], 2);
                    $lines[] = ['total' => ['amount' => $amount, 'currency' => 'INR']];
                    $total = bcadd($total, $amount, 2);
                }

                return Http::response(['data' => ['currency' => 'INR', 'lines' => $lines, 'totals' => ['total' => ['amount' => $total, 'currency' => 'INR']], 'commitments' => []]]);
            })(),
            str_ends_with($path, '/unbilled-charges') => Http::response(['data' => test()->charges ?? []]),
            str_ends_with($path, '/resources') => Http::response(['data' => ['object' => 'billable_resource']], 201),
            str_ends_with($path, '/resource-events') => Http::response(['data' => ['object' => 'billable_resource']]),
            str_ends_with($path, '/subscriptions') => Http::response(['data' => ['id' => 'sub_1']], 201),
            str_contains($path, '/resource-types/') => Http::response(['data' => ['object' => 'resource_type']]),
            (bool) preg_match('#/catalog/(services|meters)/[^/]+$#', $path) => Http::response(['data' => ['object' => 'catalog_item']]),
            $request->method() === 'GET' && str_ends_with($path, '/catalog/mappings') => Http::response(['data' => [], 'meta' => ['has_more' => false]]),
            str_ends_with($path, '/catalog/mappings') => Http::response(['data' => ['object' => 'catalog_mapping']], 201),
            default => Http::response(['data' => []]),
        };
    });
}

function newCluster(array $overrides = []): array
{
    return ['name' => 'prod', 'region_id' => test()->region->id, 'kubernetes_version_id' => test()->version->id, 'size_id' => test()->plan->id, 'workers' => 2, ...$overrides];
}

it('offers the regions, versions and plans a cluster can be made with', function (): void {
    $options = $this->getJson("{$this->base}/options")->assertOk()->json('data.regions.0');
    expect($options['versions'][0]['name'])->toBe('1.26.0')->and(collect($options['plans'])->pluck('id'))->toContain($this->plan->id)
        ->and(collect($options['plans'])->every(fn ($p) => $p['cpu'] >= 2 && $p['memory_mb'] >= 2048))->toBeTrue();

    // A plan on a custom CloudStack offering (vCPU and memory set per machine): CKS refuses it, so it isn't offered.
    ProductOffering::query()->where('product_id', $this->plan->id)->where('region_id', $this->region->id)->update(['details' => ['name' => 'Custom Offering', 'custom' => true]]);
    expect(collect($this->getJson("{$this->base}/options")->json('data.regions.0.plans'))->pluck('id'))->not->toContain($this->plan->id);
    $this->postJson($this->base, newCluster())->assertUnprocessable()->assertJsonValidationErrors(['size_id' => "can't be used for Kubernetes nodes"]);
});

it('creates a cluster in the background, runs it, stops, starts and deletes it, telling its creator when ready', function (): void {
    Notification::fake();
    $id = $this->postJson($this->base, newCluster(['ha' => true]))->assertCreated()->assertJsonPath('data.status', 'provisioning')
        ->assertJsonPath('data.control_nodes', 3)->assertJsonPath('data.ha', true)->json('data.id');
    $this->travel(9)->seconds();
    $cluster = $this->getJson("{$this->base}/{$id}")->assertOk()->assertJsonPath('data.status', 'running')->json('data');
    expect($cluster['endpoint'])->toStartWith('https://')->and(collect($cluster['nodes'])->countBy('role')->all())->toEqual(['control' => 3, 'worker' => 2]);
    // The rules CloudStack keeps on its IP: the API and SSH open, SSH forwarded to each node, the API balanced over 3 control nodes.
    $rules = $this->getJson("{$this->base}/{$id}/rules")->assertOk()->json('data');
    expect(collect($rules['firewall'])->pluck('start_port')->all())->toBe([2222, 6443])->and($rules['port_forwarding'])->toHaveCount(5)
        ->and($rules['port_forwarding'][0])->toMatchArray(['public_start' => 2222, 'private_start' => 22])->and($rules['port_forwarding'][0]['virtual_machine_name'])->toContain('prod-control')
        ->and($rules['load_balancing'][0])->toMatchArray(['public_port' => 6443])->and($rules['load_balancing'][0]['nodes'])->toHaveCount(3);
    Notification::assertSentTo($this->owner, PortalMessage::class, fn (PortalMessage $m) => $m->template === 'kubernetes.ready' && $m->vars['nodes'] === '5');
    // A node's console (for when SSH doesn't answer), in the activity; its disk shown with it.
    $node = $cluster['nodes'][0];
    expect($node['disk_gb'])->toBe($this->plan->disk_gb > 0 ? $this->plan->disk_gb : 30);
    $this->postJson("{$this->base}/{$id}/nodes/{$node['id']}/console")->assertOk()->assertJsonPath('data.object', 'node_console')->assertJsonPath('data.url', fn (string $url) => str_starts_with($url, 'https://'));
    $this->postJson("{$this->base}/{$id}/nodes/".Str::uuid().'/console')->assertNotFound();
    $this->get("{$this->base}/{$id}/kubeconfig")->assertOk()->assertHeader('Content-Disposition', 'attachment; filename="prod.kubeconfig"')->assertSee('server: https://', false);

    $this->postJson("{$this->base}/{$id}/stop")->assertStatus(202)->assertJsonPath('data.status', 'stopping');
    $this->postJson("{$this->base}/{$id}/start")->assertConflict();   // still stopping
    $this->travel(9)->seconds();
    $this->getJson("{$this->base}/{$id}")->assertJsonPath('data.status', 'stopped');
    $this->postJson("{$this->base}/{$id}/start")->assertStatus(202);
    $this->travel(9)->seconds();
    $this->deleteJson("{$this->base}/{$id}", ['confirm_name' => 'nope'])->assertUnprocessable();
    $this->deleteJson("{$this->base}/{$id}", ['confirm_name' => 'prod'])->assertStatus(202)->assertJsonPath('data.status', 'deleting');
    $this->travel(9)->seconds();
    $this->getJson("{$this->base}/{$id}")->assertJsonPath('data.status', 'deleted')->assertJsonCount(0, 'data.nodes');
    expect(collect($this->getJson("{$this->base}/{$id}")->json('data.events'))->pluck('action')->unique()->values()->all())->toEqual(['delete', 'start', 'stop', 'console', 'create']);
});

it('turns autoscaling on once a cluster created with it runs', function (): void {
    $id = $this->postJson($this->base, newCluster(['autoscaling' => true, 'min_workers' => 1, 'max_workers' => 4]))->assertCreated()->json('data.id');
    $this->travel(9)->seconds();
    $this->getJson("{$this->base}/{$id}")->assertJsonPath('data.status', 'scaling')->assertJsonPath('data.autoscaling', ['min' => 1, 'max' => 4]);
    $this->travel(9)->seconds();
    $this->getJson("{$this->base}/{$id}")->assertJsonPath('data.status', 'running')->assertJsonPath('data.autoscaling', ['min' => 1, 'max' => 4]);

    // The simulated autoscaler under load: workers move within 1–4, nodes join or leave and are billed or ended at once.
    $this->sent = [];
    $this->artisan('platform:simulator:autoscale', ['--chance' => 100])->assertSuccessful();
    $cluster = $this->getJson("{$this->base}/{$id}")->assertJsonPath('data.status', 'running')->json('data');
    expect($cluster['workers'])->toBeGreaterThanOrEqual(1)->toBeLessThanOrEqual(4)->not->toBe(2)
        ->and(collect($cluster['nodes'])->where('role', 'worker'))->toHaveCount($cluster['workers'])
        ->and(collect($cluster['events'])->firstWhere('action', 'autoscale')['message'])->toStartWith('Autoscaler (simulated load): 2 → ')
        ->and(collect($this->sent)->where('external_resource_type', 'compute.instance')->where('type', $cluster['workers'] > 2 ? null : 'terminated'))->toHaveCount(abs($cluster['workers'] - 2));
});

it('refuses plans below the version\'s minimum, HA or autoscaling the version lacks, and more clusters than the limit', function (): void {
    $tiny = Size::query()->where('cpu', '<', 2)->firstOrFail();
    $tiny->update(['is_enabled' => true]);
    $this->postJson($this->base, newCluster(['size_id' => $tiny->id]))->assertUnprocessable()->assertJsonValidationErrors(['size_id' => 'needs at least 2 vCPU']);
    $this->postJson($this->base, newCluster(['autoscaling' => true, 'min_workers' => 3, 'max_workers' => 2]))->assertUnprocessable()->assertJsonValidationErrors(['max_workers']);
    KubernetesVersion::query()->update(['supports_ha' => false]);
    $this->postJson($this->base, newCluster(['ha' => true]))->assertUnprocessable()->assertJsonValidationErrors(['ha']);

    // A cluster's nodes count as machines too: past the limit, refused on workers.
    app(Quotas::class)->setOverride($this->org, 'compute.machines', null, 3);
    $this->postJson($this->base, newCluster(['workers' => 3]))->assertUnprocessable()->assertJsonValidationErrors(['workers' => 'machines']);
    app(Quotas::class)->setOverride($this->org, 'compute.machines', null, 50);
    foreach (['a', 'b', 'c'] as $name) {
        $this->postJson($this->base, newCluster(['name' => "c-{$name}", 'workers' => 1]))->assertCreated();
    }
    $this->postJson($this->base, newCluster(['name' => 'c-d', 'workers' => 1]))->assertUnprocessable()->assertJsonValidationErrors(['name']);   // 3 clusters per tier
    expect(KubernetesCluster::query()->count())->toBe(3);
});

it('scales a running cluster, removes chosen nodes, turns autoscaling on and off, and upgrades it', function (): void {
    $this->withoutMiddleware(ThrottleRequests::class);   // many changes in a minute (the limits are per user, shared)
    $id = $this->postJson($this->base, newCluster(['workers' => 3]))->assertCreated()->json('data.id');
    $this->travel(9)->seconds();
    $this->getJson("{$this->base}/{$id}")->assertJsonPath('data.status', 'running')->assertJsonCount(0, 'data.upgrades');

    $this->postJson("{$this->base}/{$id}/scale", ['workers' => 4])->assertStatus(202)->assertJsonPath('data.status', 'scaling');
    $this->postJson("{$this->base}/{$id}/scale", ['workers' => 5])->assertConflict();   // one change at a time
    $this->travel(9)->seconds();
    $nodes = $this->getJson("{$this->base}/{$id}")->assertJsonPath('data.workers', 4)->json('data.nodes');
    $worker = collect($nodes)->firstWhere('role', 'worker')['id'];
    $control = collect($nodes)->firstWhere('role', 'control')['id'];
    $this->postJson("{$this->base}/{$id}/scale", ['remove_node_ids' => [$control]])->assertUnprocessable()->assertJsonValidationErrors(['remove_node_ids']);
    $this->postJson("{$this->base}/{$id}/scale", ['remove_node_ids' => [$worker]])->assertStatus(202);
    $this->travel(9)->seconds();
    $after = $this->getJson("{$this->base}/{$id}")->assertJsonPath('data.workers', 3)->json('data.nodes');
    expect(collect($after)->pluck('id'))->not->toContain($worker);

    $this->postJson("{$this->base}/{$id}/autoscaling", ['enabled' => true, 'min_workers' => 2, 'max_workers' => 6])->assertStatus(202);
    $this->travel(9)->seconds();
    $this->getJson("{$this->base}/{$id}")->assertJsonPath('data.autoscaling', ['min' => 2, 'max' => 6]);
    $this->postJson("{$this->base}/{$id}/scale", ['workers' => 4])->assertUnprocessable()->assertJsonValidationErrors(['workers' => 'Autoscaling']);
    $this->postJson("{$this->base}/{$id}/autoscaling", ['enabled' => false])->assertStatus(202);
    $this->travel(9)->seconds();
    $this->getJson("{$this->base}/{$id}")->assertJsonPath('data.autoscaling', null);

    // A newer version appears in the cloud; staff offer it; the cluster upgrades.
    DB::table('sim_kubernetes_versions')->insert(['id' => (string) Str::uuid7(), 'name' => '1.27.3', 'semantic_version' => '1.27.3', 'min_cpu' => 2, 'min_memory_mb' => 2048,
        'supports_ha' => true, 'supports_autoscaling' => true, 'state' => 'Enabled']);
    app(KubernetesVersions::class)->syncAll();
    KubernetesVersion::query()->update(['is_enabled' => true]);
    $newer = $this->getJson("{$this->base}/{$id}")->assertJsonPath('data.upgrades.0.name', '1.27.3')->json('data.upgrades.0.id');
    $this->postJson("{$this->base}/{$id}/upgrade", ['kubernetes_version_id' => $this->version->id])->assertUnprocessable();   // not newer
    $this->postJson("{$this->base}/{$id}/upgrade", ['kubernetes_version_id' => $newer])->assertStatus(202)->assertJsonPath('data.status', 'upgrading');
    $this->travel(9)->seconds();
    $this->getJson("{$this->base}/{$id}")->assertJsonPath('data.status', 'running')->assertJsonPath('data.version.name', '1.27.3')->assertJsonCount(0, 'data.upgrades');
});

it('bills the cluster fee, its IP, each node and its disk from when they run, following scaling, until deleted', function (): void {
    $this->withoutMiddleware(ThrottleRequests::class);
    $fee = Extra::query()->create(['kind' => 'cloud_unit', 'code' => 'k8s-cluster', 'name' => 'Kubernetes cluster', 'is_enabled' => true,
        'cloudbill_meter' => 'kubernetes.cluster.hours']);
    CloudServiceCharge::query()->updateOrCreate(['service_key' => 'kubernetes', 'unit' => 'cluster_hour'], ['extra_id' => $fee->id]);
    expect($fee->offeringCode())->toBe('cloud.kubernetes.cluster');
    Extra::query()->where('kind', 'public_ipv4')->update(['is_enabled' => true]);
    $disk = $this->plan->disk_gb > 0 ? 0 : 40;

    // ₹5 fee + 3 nodes × ₹1 + 3 × 40 GB × ₹1 (plans without a disk) + IP ₹1, per hour; × 730 a month.
    $perHour = 5 + 3 + 3 * $disk + 1;
    $this->postJson("{$this->base}/estimate", ['region_id' => $this->region->id, 'size_id' => $this->plan->id, 'workers' => 2, 'node_disk_gb' => 40])->assertOk()
        ->assertJsonPath('data.per_month', number_format($perHour * 730, 2, '.', ''))->assertJsonPath('data.nodes', 3);

    $id = $this->postJson($this->base, newCluster(['node_disk_gb' => 40]))->assertCreated()->json('data.id');
    expect($this->sent)->toBe([]);   // nothing billed until it runs
    $this->travel(9)->seconds();
    $this->getJson("{$this->base}/{$id}")->assertJsonPath('data.status', 'running');
    $registered = collect($this->sent)->whereNotNull('external_resource_type')->countBy('external_resource_type')->all();
    expect($registered)->toEqual(['kubernetes.cluster' => 1, 'network.ip_address' => 1, 'compute.instance' => 3, ...($disk ? ['storage.volume' => 3] : [])])
        ->and(collect($this->sent)->firstWhere('external_resource_type', 'kubernetes.cluster')['offering_reference'])->toBe('cloud.kubernetes.cluster');

    // In Subscriptions: one line for the cluster (its nodes, disks and IP included), hourly, linked by kind.
    $sub = collect($this->getJson("/api/v1/organizations/{$this->org}/subscriptions")->assertOk()->json('data'))->firstWhere('kind', 'kubernetes');
    expect($sub)->toMatchArray(['id' => $id, 'name' => 'prod', 'billing' => 'hourly', 'ended_at' => null])->and($sub['details'][0])->toStartWith('3 nodes');

    // Each plan's price per node an hour, as sizes show theirs.
    expect(collect($this->getJson("{$this->base}/options")->json('data.regions.0.plans'))->firstWhere('id', $this->plan->id)['price_per_hour'])->toBe(['amount' => '1.00', 'currency' => 'INR']);

    // What it costs now, part by part, and with autoscaling between 1 and 4 workers.
    $cost = $this->getJson("{$this->base}/{$id}")->json('data.cost');
    expect($cost['per_hour'])->toBe(number_format($perHour, 2, '.', ''))->and($cost['per_month'])->toBe(number_format($perHour * 730, 2, '.', ''))
        ->and(collect($cost['parts'])->pluck('quantity', 'part')->all())->toBe(['cluster' => 1, 'nodes' => 3, ...($disk ? ['disks' => 120] : []), 'public_ipv4' => 1])
        ->and($cost['autoscaling'])->toBeNull();
    $this->getJson($this->base)->assertJsonPath('data.0.cost.per_month', number_format($perHour * 730, 2, '.', ''))->assertOk();
    $this->postJson("{$this->base}/{$id}/autoscaling", ['enabled' => true, 'min_workers' => 1, 'max_workers' => 4])->assertStatus(202);
    $this->travel(9)->seconds();
    $range = $this->getJson("{$this->base}/{$id}")->json('data.cost.autoscaling');
    $hour = fn (int $workers): int => 5 + (1 + $workers) * (1 + $disk) + 1;
    $at = fn (int $workers): string => number_format($hour($workers) * 730, 2, '.', '');
    expect($range)->toBe(['min_workers' => 1, 'max_workers' => 4, 'min_per_hour' => number_format($hour(1), 2, '.', ''), 'max_per_hour' => number_format($hour(4), 2, '.', ''),
        'min_per_month' => $at(1), 'max_per_month' => $at(4)]);
    $this->postJson("{$this->base}/{$id}/autoscaling", ['enabled' => false])->assertStatus(202);
    $this->travel(9)->seconds();
    $this->getJson("{$this->base}/{$id}")->assertOk();

    // A worker added: billed from now; one removed: ended.
    $this->sent = [];
    $this->postJson("{$this->base}/{$id}/scale", ['workers' => 3])->assertStatus(202);
    $this->travel(9)->seconds();
    $this->artisan('platform:kubernetes:sync')->assertSuccessful();
    expect(collect($this->sent)->where('external_resource_type', 'compute.instance')->count())->toBe(1);
    $worker = collect($this->getJson("{$this->base}/{$id}")->json('data.nodes'))->firstWhere('role', 'worker')['id'];
    $this->sent = [];
    $this->postJson("{$this->base}/{$id}/scale", ['remove_node_ids' => [$worker]])->assertStatus(202);
    $this->travel(9)->seconds();
    $this->artisan('platform:kubernetes:sync')->assertSuccessful();
    expect(collect($this->sent)->where('type', 'terminated')->pluck('external_resource_id')->unique()->all())->toBe([$worker]);

    // Spend since the last invoice: the fee, IP, every node and disk (removed ones too) add up under the cluster.
    $node = KubernetesNode::query()->where('kubernetes_cluster_id', $id)->firstOrFail();
    $charges = [['external_resource_type' => 'kubernetes.cluster', 'external_resource_id' => $id, 'display_name' => 'Kubernetes cluster prod', 'amount' => ['amount' => '10.00']],
        ['external_resource_type' => 'network.ip_address', 'external_resource_id' => $id, 'amount' => ['amount' => '2.00']],
        ['external_resource_type' => 'compute.instance', 'external_resource_id' => $node->id, 'amount' => ['amount' => '3.50']],
        ['external_resource_type' => 'compute.instance', 'external_resource_id' => $worker, 'amount' => ['amount' => '1.25']]];
    $grouped = Spend::owner('compute.instance', $worker);
    expect($grouped)->toBe(['kubernetes', $id, "node:{$worker}"])->and(Spend::owner('network.ip_address', $id))->toBe(['kubernetes', $id, 'public_ipv4']);
    Cache::forget('billing.spend.ba_1');   // Subscriptions read it (empty) a moment ago
    $this->charges = ['currency' => 'INR', 'total' => ['amount' => '16.75'], 'other' => ['amount' => '0'], 'resources' => $charges];
    $spent = app(Spend::class)->of(BillingProfile::query()->where('organization_id', $this->org)->sole())['resources'];
    expect($spent)->toHaveCount(1)->and($spent[0])->toMatchArray(['kind' => 'kubernetes', 'id' => $id, 'name' => 'Kubernetes cluster prod', 'amount' => ['amount' => '16.75', 'currency' => 'INR']]);

    // Deleted: everything still billed ends.
    $this->sent = [];
    $this->deleteJson("{$this->base}/{$id}", ['confirm_name' => 'prod'])->assertStatus(202);
    $this->travel(9)->seconds();
    $this->artisan('platform:kubernetes:sync')->assertSuccessful();
    expect(collect($this->sent)->where('type', 'terminated')->countBy('external_resource_type')->all())
        ->toEqual(['kubernetes.cluster' => 1, 'network.ip_address' => 1, 'compute.instance' => 3, ...($disk ? ['storage.volume' => 3] : [])]);
    $this->artisan('platform:kubernetes:sync')->assertSuccessful();
    expect(KubernetesCluster::query()->find($id)->billing_ended_at)->not->toBeNull();
    // Ended: under "Ended" in Subscriptions.
    expect(collect($this->getJson("/api/v1/organizations/{$this->org}/subscriptions")->json('data'))->firstWhere('kind', 'kubernetes')['ended_at'])->not->toBeNull();
});
