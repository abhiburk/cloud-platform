<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Modules\Infrastructure\Application\Connections;
use Modules\Infrastructure\Contracts\DeployVirtualMachine;
use Modules\Infrastructure\Contracts\InventoryKind;
use Modules\Infrastructure\Contracts\ProviderError;
use Modules\Infrastructure\Domain\Connection;
use Modules\Infrastructure\Domain\Provider;

/* The real CloudStack connector (ADMIN_PLAN §3 step 3), against faked CloudStack answers. */

beforeEach(function (): void {
    $this->connection = Connection::query()->create(['provider_id' => Provider::query()->where('code', 'cloudstack')->value('id'), 'name' => 'QA', 'code' => 'qa',
        'endpoint' => 'https://cs.test/client/api', 'credentials' => ['api_key' => 'KEY', 'secret_key' => 'SECRET'], 'parent_domain_id' => 'dom-1',
        'services' => ['virtual_machines', 'volumes']])->load('provider');
});

function answer(string $command, array $content): array
{
    return [strtolower($command).'response' => $content];
}

it('signs every request (sorted, lower-cased, HMAC-SHA1 of the secret) and checks the parent domain', function (): void {
    Http::fake([
        'cs.test/*command=listZones*' => Http::response(answer('listZones', ['count' => 1, 'zone' => [['id' => 'z1', 'name' => 'Zone One', 'networktype' => 'Advanced']]])),
        'cs.test/*command=listDomains*' => Http::response(answer('listDomains', ['count' => 1, 'domain' => [['id' => 'dom-1', 'name' => 'example.com', 'path' => 'ROOT/example.com']]])),
        'cs.test/*command=listDomainChildren*' => Http::response(answer('listDomainChildren', [])),
    ]);
    expect(app(Connections::class)->check($this->connection))->toBeTrue();

    Http::assertSent(function (Request $r): bool {
        parse_str((string) parse_url($r->url(), PHP_URL_QUERY), $q);
        $signature = $q['signature'];
        unset($q['signature']);
        ksort($q);
        $query = implode('&', array_map(static fn ($k, $v) => $k.'='.rawurlencode((string) $v), array_keys($q), $q));

        return $q['apikey'] === 'KEY' && $signature === base64_encode(hash_hmac('sha1', strtolower($query), 'SECRET', true));
    });
    Http::assertNotSent(fn (Request $r): bool => str_contains($r->url(), 'SECRET'));   // the secret never travels
});

it('fails the check when the parent domain is not visible to the keys, and passes CloudStack\'s own errors on', function (): void {
    Http::fake([
        'cs.test/*command=listZones*' => Http::response(answer('listZones', ['zone' => [['id' => 'z1', 'name' => 'Zone One']]])),
        'cs.test/*command=listDomains*' => Http::response(answer('listDomains', ['errorcode' => 431, 'errortext' => 'Unable to find domain by id']), 431),
        'cs.test/*command=listStoragePools*' => Http::response(answer('listStoragePools', ['errorcode' => 432, 'errortext' => 'The API does not exist']), 432),
    ]);
    expect(app(Connections::class)->check($this->connection))->toBeFalse()
        ->and($this->connection->refresh()->last_error)->toBe('Unable to find domain by id');
    expect(fn () => app(Connections::class)->for($this->connection->load('provider'))->inventory(InventoryKind::PrimaryStorage))
        ->toThrow(ProviderError::class, 'listStoragePools is not available to these keys (it needs a root administrator).');
});

it('deploys with the connection\'s settings and reads jobs back', function (): void {
    $this->connection->update(['settings' => ['hypervisor' => '', 'userdata_post' => true]]);
    Http::fake([
        'cs.test/client/api' => Http::response(answer('deployVirtualMachine', ['id' => 'vm-1', 'jobid' => 'job-1'])),
        'cs.test/*command=queryAsyncJobResult*' => Http::sequence()
            ->push(answer('queryAsyncJobResult', ['jobstatus' => 0, 'jobinstancetype' => 'VirtualMachine', 'jobinstanceid' => 'vm-1', 'cmd' => 'org.apache.cloudstack.api.command.user.vm.DeployVMCmd']))
            ->push(answer('queryAsyncJobResult', ['jobstatus' => 2, 'jobinstancetype' => 'VirtualMachine', 'jobinstanceid' => 'vm-1', 'cmd' => 'org.apache.cloudstack.api.command.user.vm.DeployVMCmd',
                'jobresult' => ['errorcode' => 530, 'errortext' => 'Insufficient capacity']])),
    ]);
    $cloud = app(Connections::class)->for($this->connection->refresh()->load('provider'));
    $job = $cloud->deployVirtualMachine(new DeployVirtualMachine('Web 1', 'z1', 't1', 'so1', password: 'Secret-pass-1', networkId: 'n1', userData: "#cloud-config\n"));
    expect($job->virtualMachineId)->toBe('vm-1')->and($job->status)->toBe('pending');
    Http::assertSent(fn (Request $r): bool => $r->method() === 'POST' && $r['command'] === 'deployVirtualMachine' && $r['name'] === 'web-1'
        && $r['userdata'] === base64_encode("#cloud-config\n") && ! isset($r['hypervisor']) && $r['networkids'] === 'n1');

    expect($cloud->job('job-1')->status)->toBe('pending');
    $failed = $cloud->job('job-1');
    expect($failed->status)->toBe('failed')->and($failed->error)->toBe('Insufficient capacity')->and($failed->operation)->toBe('deploy_vm');
});

it('gives custom offerings the plan\'s CPU and memory, and a CPU speed only when the offering leaves it open', function (): void {
    $this->connection->update(['settings' => ['custom_cpu_speed_mhz' => 2500]]);
    Http::fake([
        'cs.test/*command=listServiceOfferings*id=open*' => Http::response(answer('listServiceOfferings', ['count' => 1, 'serviceoffering' => [['id' => 'open', 'iscustomized' => true]]])),
        'cs.test/*command=listServiceOfferings*id=fixed*' => Http::response(answer('listServiceOfferings', ['count' => 1, 'serviceoffering' => [['id' => 'fixed', 'iscustomized' => true, 'cpuspeed' => 1000]]])),
        'cs.test/*command=scaleVirtualMachine*' => Http::response(answer('scaleVirtualMachine', ['jobid' => 'job-2'])),
        'cs.test/client/api' => Http::response(answer('deployVirtualMachine', ['id' => 'vm-1', 'jobid' => 'job-1'])),
    ]);
    $cloud = app(Connections::class)->for($this->connection->refresh()->load('provider'));
    $cloud->deployVirtualMachine(new DeployVirtualMachine('Web 1', 'z1', 't1', 'open', networkId: 'n1', cpu: 2, memoryMb: 4096));
    Http::assertSent(fn (Request $r): bool => str_contains($r->body(), 'command=deployVirtualMachine') && str_contains($r->body(), 'cpuNumber=2&details%5B0%5D.cpuSpeed=2500&details%5B0%5D.memory=4096'));
    $cloud->scaleVirtualMachine('vm-1', 'fixed', 4, 8192);
    Http::assertSent(fn (Request $r): bool => str_contains($r->url(), 'command=scaleVirtualMachine') && str_contains($r->url(), 'cpuNumber=4') && ! str_contains($r->url(), 'cpuSpeed'));
});

it('needs the region\'s disk offering for volumes before creating a volume', function (): void {
    Http::fake();
    expect(fn () => app(Connections::class)->for($this->connection)->createVolume('data', 'z1', 10))
        ->toThrow(ProviderError::class, 'disk offering for volumes');
    Http::assertNothingSent();
});
