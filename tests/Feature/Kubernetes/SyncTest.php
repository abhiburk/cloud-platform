<?php

declare(strict_types=1);

use App\Filament\Resources\Catalog\Pages\ManageKubernetesVersions;
use App\Filament\Widgets\NeedsAttention;
use App\Filament\Widgets\RelatedRecordsTable;
use App\Models\Staff;
use App\Models\User;
use Filament\Facades\Filament;
use Livewire\Livewire;
use Modules\Catalog\Domain\Region;
use Modules\Catalog\Domain\Size;
use Modules\Infrastructure\Contracts\CreateKubernetesCluster;
use Modules\Infrastructure\Domain\Connection;
use Modules\Infrastructure\Simulated\SimulatedCatalog;
use Modules\Infrastructure\Simulated\SimulatedCloudStack;
use Modules\Kubernetes\Application\ClusterSync;
use Modules\Kubernetes\Application\KubernetesVersions;
use Modules\Kubernetes\Domain\ClusterStatus;
use Modules\Kubernetes\Domain\KubernetesCluster;
use Modules\Kubernetes\Domain\KubernetesNode;
use Modules\Kubernetes\Domain\KubernetesVersion;
use Modules\Organizations\Application\OrganizationService;

/* Kubernetes step 2: versions synced from the clouds (staff choose), clusters kept in step with the cloud. */

beforeEach(function (): void {
    config(['infrastructure.simulated.job_seconds' => 8]);
    app()->forgetInstance(SimulatedCloudStack::class);
    app(SimulatedCatalog::class)->seed();
    importCatalog();
    $this->connection = Connection::query()->where('code', 'sim')->sole();
});

it('syncs the versions each cloud runs, new ones not offered, and lets staff offer them', function (): void {
    expect(app(KubernetesVersions::class)->syncAll())->toBe(1);
    $version = KubernetesVersion::query()->sole();
    expect($version->only(['semantic_version', 'min_cpu', 'min_memory_mb', 'supports_ha', 'is_enabled']))
        ->toBe(['semantic_version' => '1.26.0', 'min_cpu' => 2, 'min_memory_mb' => 2048, 'supports_ha' => true, 'is_enabled' => false]);

    $this->actingAs(Staff::query()->create(['name' => 'Asha', 'email' => 'asha-k8s@jeev.cloud', 'password' => 'a long staff password', 'is_active' => true]), 'staff');
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    Livewire::test(ManageKubernetesVersions::class)->assertSee(['1.26.0', '2 vCPU · 2 GB at least'])->call('updateTableColumnState', 'is_enabled', $version->id, true)->callAction('sync');
    expect($version->refresh()->is_enabled)->toBeTrue();
    $this->get('/admin/catalog/kubernetes-versions')->assertOk();

    DB::table('sim_kubernetes_versions')->update(['state' => 'Disabled']);   // CloudStack disabled it
    app(KubernetesVersions::class)->syncAll();
    expect($version->refresh()->missing_at)->not->toBeNull()->and(KubernetesVersion::query()->offered()->count())->toBe(0);
});

it('follows a cluster: its job, state, endpoint and nodes joining and leaving, until it is gone', function (): void {
    app(KubernetesVersions::class)->syncAll();
    $version = KubernetesVersion::query()->sole();
    $region = Region::query()->firstOrFail();
    $size = Size::query()->where('cpu', '>=', 2)->where('memory_mb', '>=', 2048)->firstOrFail();
    $owner = User::factory()->create()->fresh();
    $org = app(OrganizationService::class)->create($owner, 'Globex');
    $sim = app(SimulatedCloudStack::class);
    $offering = $size->offeringIn($region->id)?->offering_id;
    $job = $sim->createKubernetesCluster(new CreateKubernetesCluster('prod', $region->provider_zone_id, $version->provider_version_id, (string) $offering, 2, 1));
    $cluster = KubernetesCluster::query()->create(['organization_id' => $org->id, 'region_id' => $region->id, 'name' => 'prod', 'status' => ClusterStatus::Provisioning,
        'pending_operation' => 'create', 'provider_cluster_id' => $job->resourceId, 'provider_job_id' => $job->id, 'kubernetes_version_id' => $version->id, 'size_id' => $size->id, 'workers' => 2]);

    app(ClusterSync::class)->refresh($cluster);
    expect($cluster->refresh()->status)->toBe(ClusterStatus::Provisioning);
    $this->travel(9)->seconds();
    app(ClusterSync::class)->refresh($cluster);
    $cluster->refresh();
    expect($cluster->status)->toBe(ClusterStatus::Running)->and($cluster->endpoint)->toStartWith('https://')->and($cluster->ready_at)->not->toBeNull()
        ->and($cluster->nodes()->pluck('role')->sort()->values()->all())->toBe(['control', 'worker', 'worker'])
        ->and($cluster->events()->where('action', 'create')->where('outcome', 'succeeded')->exists())->toBeTrue();

    // Scaled in the cloud (manually or by the autoscaler): nodes join and leave.
    $sim->scaleKubernetesCluster($cluster->provider_cluster_id, 1);
    $this->travel(9)->seconds();
    app(ClusterSync::class)->refresh($cluster);
    expect($cluster->refresh()->workers)->toBe(1)->and($cluster->nodes()->where('role', 'worker')->count())->toBe(1)
        ->and(KubernetesNode::query()->whereNotNull('removed_at')->count())->toBe(1);

    $sim->deleteKubernetesCluster($cluster->provider_cluster_id);
    $this->travel(9)->seconds();
    $this->artisan('platform:kubernetes:sync')->assertSuccessful();
    expect($cluster->refresh()->status)->toBe(ClusterStatus::Deleted)->and($cluster->nodes()->count())->toBe(0);
});

it('shows staff an organization\'s clusters and the failed ones under Needs attention', function (): void {
    app(KubernetesVersions::class)->syncAll();
    $owner = User::factory()->create()->fresh();
    $org = app(OrganizationService::class)->create($owner, 'Globex');
    $base = ['organization_id' => $org->id, 'region_id' => Region::query()->firstOrFail()->id, 'kubernetes_version_id' => KubernetesVersion::query()->sole()->id,
        'size_id' => Size::query()->firstOrFail()->id, 'workers' => 2];
    KubernetesCluster::query()->create([...$base, 'name' => 'prod', 'status' => ClusterStatus::Running, 'public_ip' => '203.0.113.9']);
    KubernetesCluster::query()->create([...$base, 'name' => 'broken', 'status' => ClusterStatus::Failed, 'failure_message' => 'Not enough capacity for the nodes.']);

    $this->actingAs(Staff::query()->create(['name' => 'Asha', 'email' => 'asha-k8s2@jeev.cloud', 'password' => 'a long staff password', 'is_active' => true]), 'staff');
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    Livewire::test(RelatedRecordsTable::class, ['scope' => 'organization.kubernetes', 'ownerId' => $org->id])
        ->assertSee(['prod', 'broken', 'Not enough capacity for the nodes.', '1 control · 2 workers', '203.0.113.9']);
    expect(collect((new NeedsAttention)->items())->firstWhere('label', 'Failed Kubernetes clusters (7 days)')['count'] ?? 0)->toBe(1);
});
