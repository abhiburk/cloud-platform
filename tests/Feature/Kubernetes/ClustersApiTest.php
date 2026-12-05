<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Modules\Billing\Domain\BillingProfile;
use Modules\Catalog\Domain\CloudService;
use Modules\Catalog\Domain\Region;
use Modules\Catalog\Domain\Size;
use Modules\Infrastructure\Simulated\SimulatedCatalog;
use Modules\Infrastructure\Simulated\SimulatedCloudStack;
use Modules\Kubernetes\Application\KubernetesVersions;
use Modules\Kubernetes\Domain\KubernetesCluster;
use Modules\Kubernetes\Domain\KubernetesVersion;
use Modules\Notifications\Messages\PortalMessage;
use Modules\Quotas\Application\Quotas;

/* Kubernetes step 3: creating, starting, stopping and deleting clusters through the API (docs/KUBERNETES.md). */

beforeEach(function (): void {
    config(['cloudbill.key' => 'cbk_test_key', 'infrastructure.simulated.job_seconds' => 8]);
    app()->forgetInstance(SimulatedCloudStack::class);
    Http::fake(fn (Request $request) => str_ends_with(parse_url($request->url(), PHP_URL_PATH) ?? '', '/readiness')
        ? Http::response(['data' => ['billing_account_id' => 'ba_1', 'ready_for_service' => true, 'reason' => null]]) : Http::response(['data' => []]));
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

function newCluster(array $overrides = []): array
{
    return ['name' => 'prod', 'region_id' => test()->region->id, 'kubernetes_version_id' => test()->version->id, 'size_id' => test()->plan->id, 'workers' => 2, ...$overrides];
}

it('offers the regions, versions and plans a cluster can be made with', function (): void {
    $options = $this->getJson("{$this->base}/options")->assertOk()->json('data.regions.0');
    expect($options['versions'][0]['name'])->toBe('1.26.0')->and(collect($options['plans'])->pluck('id'))->toContain($this->plan->id)
        ->and(collect($options['plans'])->every(fn ($p) => $p['cpu'] >= 2 && $p['memory_mb'] >= 2048))->toBeTrue();
});

it('creates a cluster in the background, runs it, stops, starts and deletes it, telling its creator when ready', function (): void {
    Notification::fake();
    $id = $this->postJson($this->base, newCluster(['ha' => true]))->assertCreated()->assertJsonPath('data.status', 'provisioning')
        ->assertJsonPath('data.control_nodes', 3)->assertJsonPath('data.ha', true)->json('data.id');
    $this->travel(9)->seconds();
    $cluster = $this->getJson("{$this->base}/{$id}")->assertOk()->assertJsonPath('data.status', 'running')->json('data');
    expect($cluster['endpoint'])->toStartWith('https://')->and(collect($cluster['nodes'])->countBy('role')->all())->toEqual(['control' => 3, 'worker' => 2]);
    Notification::assertSentTo($this->owner, PortalMessage::class, fn (PortalMessage $m) => $m->template === 'kubernetes.ready' && $m->vars['nodes'] === '5');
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
    expect(collect($this->getJson("{$this->base}/{$id}")->json('data.events'))->pluck('action')->unique()->values()->all())->toEqual(['delete', 'start', 'stop', 'create']);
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
    $this->withoutMiddleware(Illuminate\Routing\Middleware\ThrottleRequests::class);   // many changes in a minute (the limits are per user, shared)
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
