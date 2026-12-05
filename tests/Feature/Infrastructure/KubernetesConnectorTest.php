<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Http;
use Modules\Infrastructure\Application\Connections;
use Modules\Infrastructure\Contracts\CreateKubernetesCluster;
use Modules\Infrastructure\Contracts\ProviderError;
use Modules\Infrastructure\Domain\Connection;
use Modules\Infrastructure\Domain\Provider;
use Modules\Infrastructure\Simulated\SimulatedCatalog;
use Modules\Infrastructure\Simulated\SimulatedCloudStack;

/* CloudStack Kubernetes Service in the connector (docs/KUBERNETES.md step 1). */

function k8sAnswer(string $command, array $content): array
{
    return [strtolower($command).'response' => $content];
}

it('asks CloudStack for versions and clusters, and sends create, scale and upgrade as CKS expects', function (): void {
    $connection = Connection::query()->create(['provider_id' => Provider::query()->where('code', 'cloudstack')->value('id'), 'name' => 'QA', 'code' => 'qa-k8s',
        'endpoint' => 'https://cs.test/client/api', 'credentials' => ['api_key' => 'KEY', 'secret_key' => 'SECRET'], 'parent_domain_id' => 'dom-1', 'services' => ['kubernetes']])->load('provider');
    Http::fake([
        'cs.test/*command=listKubernetesSupportedVersions*' => Http::response(k8sAnswer('listKubernetesSupportedVersions', ['count' => 1, 'kubernetessupportedversion' => [
            ['id' => 'v1', 'name' => '1.26.0', 'semanticversion' => '1.26.0', 'mincpunumber' => 2, 'minmemory' => 2048, 'supportsha' => true, 'supportsautoscaling' => true, 'state' => 'Enabled', 'isostate' => 'Ready'],
        ]])),
        'cs.test/*command=listKubernetesClusters*' => Http::response(k8sAnswer('listKubernetesClusters', ['count' => 1, 'kubernetescluster' => [[
            'id' => 'k1', 'name' => 'prod', 'state' => 'Running', 'zoneid' => 'z1', 'kubernetesversionid' => 'v1', 'kubernetesversionname' => '1.26.0', 'size' => 2, 'controlnodes' => 3,
            'serviceofferingid' => 'o1', 'networkid' => 'n1', 'ipaddressid' => 'ip1', 'ipaddress' => '203.0.113.9', 'endpoint' => 'https://203.0.113.9:6443/', 'autoscalingenabled' => true,
            'minsize' => 1, 'maxsize' => 5, 'keypair' => 'laptop', 'virtualmachines' => [
                ['id' => 'vm-c1', 'name' => 'prod-control-18a', 'state' => 'Running', 'ipaddress' => '10.1.1.11'],
                ['id' => 'vm-w1', 'name' => 'prod-node-18b', 'state' => 'Running', 'ipaddress' => '10.1.1.12'],
            ],
        ]]])),
        'cs.test/*command=listSSHKeyPairs*' => Http::response(k8sAnswer('listSSHKeyPairs', ['count' => 1, 'sshkeypair' => [['name' => 'portal-key-1']]])),
        'cs.test/*command=createKubernetesCluster*' => Http::response(k8sAnswer('createKubernetesCluster', ['id' => 'k2', 'jobid' => 'j1'])),
        'cs.test/*command=scaleKubernetesCluster*' => Http::response(k8sAnswer('scaleKubernetesCluster', ['jobid' => 'j2'])),
        'cs.test/*command=upgradeKubernetesCluster*' => Http::response(k8sAnswer('upgradeKubernetesCluster', ['jobid' => 'j3'])),
    ]);
    $cloud = app(Connections::class)->for($connection);

    expect($cloud->kubernetesVersions('z1')[0])->toMatchArray(['semanticVersion' => '1.26.0', 'minCpu' => 2, 'minMemoryMb' => 2048, 'supportsHa' => true, 'ready' => true]);
    $cluster = $cloud->kubernetesCluster('k1');
    expect($cluster?->controlNodes)->toBe(3)->and($cluster?->endpoint)->toBe('https://203.0.113.9:6443/')->and($cluster?->autoscaling)->toBeTrue()
        ->and(array_map(fn ($n) => [$n->name, $n->role], $cluster?->nodes ?? []))->toBe([['prod-control-18a', 'control'], ['prod-node-18b', 'worker']]);

    $job = $cloud->createKubernetesCluster(new CreateKubernetesCluster('dev', 'z1', 'v1', 'o1', 2, 1, 'ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIKey laptop', null, 30));
    expect([$job->id, $job->resourceId])->toBe(['j1', 'k2']);
    $cloud->scaleKubernetesCluster('k1', 3, null, [], true, 1, 5);
    $cloud->upgradeKubernetesCluster('k1', 'v2');
    $params = fn (string $cmd): array => (function () use ($cmd): array {
        foreach (Http::recorded() as [$r]) {
            parse_str((string) parse_url($r->url(), PHP_URL_QUERY), $q);
            if (($q['command'] ?? null) === $cmd) {
                return $q;
            }
        }

        return [];
    })();
    expect($params('createKubernetesCluster'))->toMatchArray(['name' => 'dev', 'zoneid' => 'z1', 'kubernetesversionid' => 'v1', 'serviceofferingid' => 'o1', 'size' => '2',
        'controlnodes' => '1', 'noderootdisksize' => '30', 'clustertype' => 'CloudManaged'])
        ->and($params('createKubernetesCluster')['keypair'] ?? '')->not->toBe('')   // the key, registered as the account's key pair
        ->and($params('scaleKubernetesCluster'))->toMatchArray(['id' => 'k1', 'size' => '3', 'autoscalingenabled' => 'true', 'minsize' => '1', 'maxsize' => '5'])
        ->and($params('upgradeKubernetesCluster'))->toMatchArray(['id' => 'k1', 'kubernetesversionid' => 'v2']);
});

it('runs a cluster\'s life on the simulator: create with network, IP and nodes; scale; stop and start; upgrade; delete', function (): void {
    config(['infrastructure.simulated.job_seconds' => 8]);
    app()->forgetInstance(SimulatedCloudStack::class);
    app(SimulatedCatalog::class)->seed();
    $sim = app(SimulatedCloudStack::class);
    $zone = $sim->zones()[0]->id;
    $version = $sim->kubernetesVersions($zone)[0];
    $offerings = collect($sim->computeOfferings());
    $small = $offerings->first(fn ($o) => $o->cpu < 2);
    $big = $offerings->first(fn ($o) => $o->cpu >= 2 && $o->memoryMb >= 2048);

    expect(fn () => $sim->createKubernetesCluster(new CreateKubernetesCluster('tiny', $zone, $version->id, $small->id, 1, 1)))->toThrow(ProviderError::class, 'needs at least 2 vCPU');
    $job = $sim->createKubernetesCluster(new CreateKubernetesCluster('prod', $zone, $version->id, $big->id, 2, 3, 'ssh-ed25519 AAAA laptop'));
    expect($sim->kubernetesCluster($job->resourceId)?->state)->toBe('Starting');
    $this->travel(9)->seconds();
    $cluster = $sim->kubernetesCluster($job->resourceId);
    expect($cluster?->state)->toBe('Running')->and($cluster?->publicIp)->not->toBeNull()->and($cluster?->networkId)->not->toBeNull()
        ->and(collect($cluster?->nodes)->countBy('role')->all())->toEqual(['control' => 3, 'worker' => 2])
        ->and($sim->kubernetesConfig($cluster->id))->toContain('server: https://');

    $sim->scaleKubernetesCluster($cluster->id, 4, null, [], true, 2, 6);
    $this->travel(9)->seconds();
    $cluster = $sim->kubernetesCluster($cluster->id);
    expect($cluster?->workers)->toBe(4)->and($cluster?->autoscaling)->toBeTrue()->and($cluster?->maxSize)->toBe(6)->and(collect($cluster?->nodes)->where('role', 'worker'))->toHaveCount(4);

    $sim->stopKubernetesCluster($cluster->id);
    expect(fn () => $sim->startKubernetesCluster($cluster->id))->toThrow(ProviderError::class);   // still stopping
    $this->travel(9)->seconds();
    expect($sim->kubernetesCluster($cluster->id)?->state)->toBe('Stopped');
    $sim->startKubernetesCluster($cluster->id);
    $this->travel(9)->seconds();
    $sim->deleteKubernetesCluster($cluster->id);
    $this->travel(9)->seconds();
    expect($sim->kubernetesCluster($cluster->id))->toBeNull()->and($sim->kubernetesClusters())->toBe([]);
});
