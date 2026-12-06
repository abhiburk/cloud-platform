<?php

declare(strict_types=1);

use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Modules\Infrastructure\Application\Connections;
use Modules\Infrastructure\CloudStack\CloudStackClient;
use Modules\Infrastructure\Contracts\AutoscaleCondition;
use Modules\Infrastructure\Contracts\AutoscalePolicy;
use Modules\Infrastructure\Contracts\CreateAutoscaleGroup;
use Modules\Infrastructure\Contracts\ProviderError;
use Modules\Infrastructure\Domain\Connection;
use Modules\Infrastructure\Domain\Provider;
use Modules\Infrastructure\Simulated\SimulatedCatalog;
use Modules\Infrastructure\Simulated\SimulatedCloudStack;

/* Autoscale groups in the connector (docs/MACHINE_AUTOSCALING.md). */

function qaConnection(string $code): Connection
{
    return Connection::query()->create(['provider_id' => Provider::query()->where('code', 'cloudstack')->value('id'), 'name' => 'QA', 'code' => $code,
        'endpoint' => 'https://cs.test/client/api', 'credentials' => ['api_key' => 'KEY', 'secret_key' => 'SECRET'], 'parent_domain_id' => 'dom-1', 'services' => ['virtual_machines']])->load('provider');
}

/** @return list<AutoscalePolicy> two scale-up policies (one with two conditions) and one scale-down */
function threePolicies(): array
{
    return [new AutoscalePolicy('ScaleUp', 'cpu-high', 120, 300, [new AutoscaleCondition('cpu-1', 'GT', 70)]),
        new AutoscalePolicy('ScaleUp', 'busy', 60, 300, [new AutoscaleCondition('lb-1', 'GE', 100), new AutoscaleCondition('mem-1', 'GT', 80)]),
        new AutoscalePolicy('ScaleDown', 'idle', 600, 600, [new AutoscaleCondition('cpu-1', 'LT', 20)])];
}

it('creates a group in CloudStack\'s order: each policy\'s conditions then the policy, the profile, the group; waiting for each job', function (): void {
    $commands = [];
    $n = 0;
    Http::fake(function (Request $r) use (&$commands, &$n) {
        parse_str((string) parse_url($r->url(), PHP_URL_QUERY), $q);
        $params = [...$q, ...$r->data()];
        $command = (string) ($params['command'] ?? '');
        $commands[] = [$command, $params, urldecode($r->body())];
        $answer = fn (array $content) => Http::response([strtolower($command).'response' => $content]);
        $made = ['createCondition' => 'condition', 'createAutoScalePolicy' => 'autoscalepolicy', 'createAutoScaleVmProfile' => 'autoscalevmprofile', 'createAutoScaleVmGroup' => 'autoscalevmgroup'];

        return match (true) {
            isset($made[$command]) => $answer(['jobid' => $made[$command].':'.(++$n)]),
            $command === 'queryAsyncJobResult' => (function () use ($answer, $params) {
                [$key, $id] = explode(':', (string) $params['jobid']);

                return $answer(['jobstatus' => 1, 'jobresult' => [$key => ['id' => "{$key}-{$id}"]]]);
            })(),
            $command === 'listAutoScaleVmGroups' => $answer(['count' => 1, 'autoscalevmgroup' => [['id' => 'g1', 'state' => 'Enabled']]]),
            $command === 'listSSHKeyPairs' => $answer(['count' => 1, 'sshkeypair' => [['name' => 'k']]]),
            default => $answer([]),
        };
    });
    $id = app(Connections::class)->for(qaConnection('qa-as'))->createAutoscaleGroup(new CreateAutoscaleGroup('web', 'z1', 'o1', 't1', 'n1', 'lb1', 2, 5, threePolicies(),
        ['ssh-ed25519 AAAA laptop', 'ssh-ed25519 BBBB desk'], ['aff-1'], "#cloud-config\nruncmd: [echo hi]", 30, 45, 20));
    expect($id)->toBe('autoscalevmgroup-9');
    $made = array_values(array_filter(array_column($commands, 0), static fn (string $c): bool => str_starts_with($c, 'create')));
    expect($made)->toBe(['createCondition', 'createAutoScalePolicy', 'createCondition', 'createCondition', 'createAutoScalePolicy', 'createCondition', 'createAutoScalePolicy',
        'createAutoScaleVmProfile', 'createAutoScaleVmGroup']);
    $sent = static fn (string $command, int $nth = 0): array => array_values(array_filter($commands, fn ($c) => $c[0] === $command))[$nth];
    expect($sent('createAutoScalePolicy', 1)[1])->toMatchArray(['action' => 'ScaleUp', 'name' => 'busy', 'conditionids' => 'condition-3,condition-4', 'duration' => '60', 'quiettime' => '300'])
        ->and($sent('createCondition', 2)[1])->toMatchArray(['counterid' => 'mem-1', 'relationaloperator' => 'GT', 'threshold' => '80'])
        ->and($sent('createAutoScaleVmProfile')[1])->toMatchArray(['zoneid' => 'z1', 'serviceofferingid' => 'o1', 'templateid' => 't1', 'expungevmgraceperiod' => '45',
            'userdata' => base64_encode("#cloud-config\nruncmd: [echo hi]")])
        ->and($sent('createAutoScaleVmProfile')[2])->toContain('otherdeployparams[0].name=networkids', 'otherdeployparams[0].value=n1', 'otherdeployparams[1].name=keypairs',
            'otherdeployparams[2].name=affinitygroupids', 'otherdeployparams[2].value=aff-1', 'otherdeployparams[3].name=rootdisksize', 'otherdeployparams[3].value=30')
        ->and($sent('createAutoScaleVmGroup')[1])->toMatchArray(['lbruleid' => 'lb1', 'minmembers' => '2', 'maxmembers' => '5', 'interval' => '20',
            'scaleuppolicyids' => 'autoscalepolicy-2,autoscalepolicy-5', 'scaledownpolicyids' => 'autoscalepolicy-7', 'vmprofileid' => 'autoscalevmprofile-8']);
});

it('reads a group with its policies, conditions and members; a change replaces the policies while disabled', function (): void {
    $commands = [];
    $n = 0;
    Http::fake(function (Request $r) use (&$commands, &$n) {
        parse_str((string) parse_url($r->url(), PHP_URL_QUERY), $q);
        $params = [...$q, ...$r->data()];
        $command = (string) ($params['command'] ?? '');
        $commands[] = [$command, $params];
        $answer = fn (array $content) => Http::response([strtolower($command).'response' => $content]);

        return match ($command) {
            'listAutoScaleVmGroups' => $answer(['count' => 1, 'autoscalevmgroup' => [['id' => 'g1', 'name' => 'web', 'state' => 'Enabled', 'minmembers' => 2, 'maxmembers' => 5, 'interval' => 30, 'lbruleid' => 'lb1',
                'scaleuppolicies' => [['id' => 'p1', 'name' => 'up', 'duration' => 120, 'quiettime' => 300, 'conditions' => [['id' => 'c1', 'counterid' => 'cpu-1', 'relationaloperator' => 'GT', 'threshold' => 70]]]],
                'scaledownpolicies' => [['id' => 'p2', 'name' => 'down', 'duration' => 300, 'quiettime' => 300, 'conditions' => [['id' => 'c2', 'counterid' => 'cpu-1', 'relationaloperator' => 'LT', 'threshold' => 30]]]]]]]),
            'listVirtualMachines' => $answer(['count' => 1, 'virtualmachine' => [['id' => 'vm1', 'name' => 'autoScaleVm-web-1', 'state' => 'Running', 'nic' => [['ipaddress' => '10.1.1.20']]]]]),
            'createCondition' => $answer(['jobid' => 'condition:'.(++$n)]),
            'createAutoScalePolicy' => $answer(['jobid' => 'autoscalepolicy:'.(++$n)]),
            'queryAsyncJobResult' => (function () use ($answer, $params) {
                $parts = explode(':', (string) $params['jobid']);

                return $answer(['jobstatus' => 1, 'jobresult' => count($parts) === 2 ? [$parts[0] => ['id' => "{$parts[0]}-{$parts[1]}"]] : []]);
            })(),
            default => $answer(['jobid' => 'j-'.$command]),
        };
    });
    $cloud = app(Connections::class)->for(qaConnection('qa-as2'));
    $group = $cloud->autoscaleGroup('g1');
    expect($group?->intervalSeconds)->toBe(30)->and($group?->policies)->toHaveCount(2)
        ->and($group?->policies[0])->toEqual(new AutoscalePolicy('ScaleUp', 'up', 120, 300, [new AutoscaleCondition('cpu-1', 'GT', 70, 'c1')], 'p1'))
        ->and($group?->members[0]->privateIp)->toBe('10.1.1.20');
    expect(collect($commands)->firstWhere(0, 'listVirtualMachines')[1])->toMatchArray(['listall' => 'true']);   // another account's machines

    $commands = [];
    $cloud->updateAutoscaleGroup('g1', 1, 4, 60, threePolicies());
    $names = array_values(array_filter(array_column($commands, 0), static fn (string $c): bool => ! in_array($c, ['queryAsyncJobResult', 'listAutoScaleVmGroups', 'listVirtualMachines'], true)));
    expect($names)->toBe(['disableAutoScaleVmGroup', 'createCondition', 'createAutoScalePolicy', 'createCondition', 'createCondition', 'createAutoScalePolicy', 'createCondition', 'createAutoScalePolicy',
        'updateAutoScaleVmGroup', 'enableAutoScaleVmGroup', 'deleteAutoScalePolicy', 'deleteAutoScalePolicy', 'deleteCondition', 'deleteCondition']);
    expect(collect($commands)->firstWhere(0, 'updateAutoScaleVmGroup')[1])->toMatchArray(['minmembers' => '1', 'maxmembers' => '4', 'interval' => '60',
        'scaleuppolicyids' => 'autoscalepolicy-2,autoscalepolicy-5', 'scaledownpolicyids' => 'autoscalepolicy-7']);
});

it('makes an autoscale group\'s conditions and machine profile in the organization\'s account or project, as its load balancer (seen on CloudStack 4.21)', function (): void {
    $sent = [];
    Http::fake(function (Request $r) use (&$sent) {
        parse_str((string) parse_url($r->url(), PHP_URL_QUERY), $q);
        $sent[] = [...$q, ...$r->data()];

        return Http::response(['x' => ['ok' => true]]);
    });
    $client = new CloudStackClient(app(Factory::class), 'https://cs.test/client/api', 'KEY', 'SECRET', 10);
    $client->withOwner('org-abc', 'dom-1')->call('createCondition', ['counterid' => 'c']);
    $client->withOwner('org-abc', 'dom-1')->call('createAutoScaleVmProfile', ['zoneid' => 'z'], post: true);
    $client->withOwner('org-abc', 'dom-1')->inProject('proj-1')->call('createCondition', ['counterid' => 'c']);
    expect($sent[0])->toMatchArray(['account' => 'org-abc', 'domainid' => 'dom-1'])
        ->and($sent[1])->toMatchArray(['account' => 'org-abc', 'domainid' => 'dom-1'])
        ->and($sent[2])->toMatchArray(['projectid' => 'proj-1'])->not->toHaveKey('account');
});

it('keeps autoscale groups in the simulator: the minimum at once, members within the bounds, paused, changed, deleted with members', function (): void {
    app()->forgetInstance(SimulatedCloudStack::class);
    $sim = app(SimulatedCloudStack::class);
    app(SimulatedCatalog::class)->seed();
    $zone = DB::table('sim_zones')->value('id');
    $network = (string) Str::uuid7();
    DB::table('sim_networks')->insert(['id' => $network, 'zone_id' => $zone, 'offering_id' => DB::table('sim_network_offerings')->value('id'),
        'name' => 'web-net', 'cidr' => '10.1.1.0/24', 'gateway' => '10.1.1.1', 'state' => 'Implemented', 'source_nat_ip' => '103.21.58.77', 'created_at' => now(), 'updated_at' => now()]);
    $lb = (string) Str::uuid7();
    DB::table('sim_load_balancers')->insert(['id' => $lb, 'public_ip_id' => $sim->sourceNatIpId($network), 'name' => 'web', 'algorithm' => 'roundrobin', 'protocol' => 'tcp',
        'public_port' => 80, 'private_port' => 8080, 'state' => 'Active', 'created_at' => now(), 'updated_at' => now()]);
    $policies = [new AutoscalePolicy('ScaleUp', 'up', 120, 300, [new AutoscaleCondition('sim-cpu', 'GT', 70)]), new AutoscalePolicy('ScaleDown', 'down', 300, 300, [new AutoscaleCondition('sim-cpu', 'LT', 30)])];

    expect(fn () => $sim->createAutoscaleGroup(new CreateAutoscaleGroup('web', (string) $zone, (string) DB::table('sim_compute_offerings')->value('id'), (string) DB::table('sim_templates')->value('id'),
        $network, $lb, 1, 2, [$policies[0]])))->toThrow(ProviderError::class, 'scale-down');
    $id = $sim->createAutoscaleGroup(new CreateAutoscaleGroup('web', (string) $zone, (string) DB::table('sim_compute_offerings')->value('id'), (string) DB::table('sim_templates')->value('id'),
        $network, $lb, 2, 4, $policies));
    expect($sim->autoscaleGroup($id)?->members)->toHaveCount(2)->and($sim->autoscaleGroup($id)?->policies[1]->conditions[0]->operator)->toBe('LT')
        ->and(DB::table('sim_load_balancer_members')->where('load_balancer_id', $lb)->count())->toBe(2)
        ->and(collect($sim->autoscaleCounters('VirtualRouter'))->pluck('name'))->toContain('Load Balancer - average connections per vm');
    expect($sim->simulateAutoscaleMembers($id, 9))->toBe(['from' => 2, 'to' => 4]);   // never past the maximum
    $sim->setAutoscaleGroupEnabled($id, false);
    $sim->updateAutoscaleGroup($id, 1, 3, 60, [...$policies, new AutoscalePolicy('ScaleUp', 'mem', 60, 120, [new AutoscaleCondition('sim-memory', 'GE', 85)])]);
    $group = $sim->autoscaleGroup($id);
    expect($group?->state)->toBe('disabled')->and($group?->members)->toHaveCount(3)->and($group?->policies)->toHaveCount(3)->and($group?->intervalSeconds)->toBe(60);
    $sim->deleteAutoscaleGroup($id);
    expect($sim->autoscaleGroup($id))->toBeNull()
        ->and(DB::table('sim_virtual_machines')->where('autoscale_group_id', $id)->where('state', '!=', 'Destroyed')->count())->toBe(0);
});
