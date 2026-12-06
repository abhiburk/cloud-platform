<?php

declare(strict_types=1);

use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Modules\Infrastructure\Application\Connections;
use Modules\Infrastructure\CloudStack\CloudStackClient;
use Modules\Infrastructure\Contracts\AutoscaleRule;
use Modules\Infrastructure\Contracts\CreateAutoscaleGroup;
use Modules\Infrastructure\Domain\Connection;
use Modules\Infrastructure\Domain\Provider;
use Modules\Infrastructure\Simulated\SimulatedCatalog;
use Modules\Infrastructure\Simulated\SimulatedCloudStack;

/* Autoscale groups in the connector (docs/MACHINE_AUTOSCALING.md step 1). */

it('creates an autoscale group in CloudStack\'s order: conditions, policies, profile, group; waiting for each job', function (): void {
    $connection = Connection::query()->create(['provider_id' => Provider::query()->where('code', 'cloudstack')->value('id'), 'name' => 'QA', 'code' => 'qa-as',
        'endpoint' => 'https://cs.test/client/api', 'credentials' => ['api_key' => 'KEY', 'secret_key' => 'SECRET'], 'parent_domain_id' => 'dom-1', 'services' => ['virtual_machines']])->load('provider');
    $commands = [];
    $results = ['j-c1' => ['condition' => ['id' => 'c1']], 'j-c2' => ['condition' => ['id' => 'c2']], 'j-p1' => ['autoscalepolicy' => ['id' => 'p1']],
        'j-p2' => ['autoscalepolicy' => ['id' => 'p2']], 'j-prof' => ['autoscalevmprofile' => ['id' => 'prof1']], 'j-grp' => ['autoscalevmgroup' => ['id' => 'g1']]];
    $next = ['createCondition' => ['j-c1', 'j-c2'], 'createAutoScalePolicy' => ['j-p1', 'j-p2'], 'createAutoScaleVmProfile' => ['j-prof'], 'createAutoScaleVmGroup' => ['j-grp']];
    Http::fake(function (Request $r) use (&$commands, &$next, $results) {
        parse_str((string) parse_url($r->url(), PHP_URL_QUERY), $q);
        $params = [...$q, ...$r->data()];
        $command = (string) ($params['command'] ?? '');
        $commands[] = [$command, $params, urldecode($r->body())];
        $answer = fn (array $content) => Http::response([strtolower($command).'response' => $content]);

        return match ($command) {
            'listCounters' => $answer(['count' => 2, 'counter' => [['id' => 'cpu-1', 'source' => 'CPU'], ['id' => 'mem-1', 'source' => 'MEMORY']]]),
            'queryAsyncJobResult' => $answer(['jobstatus' => 1, 'jobresult' => $results[$params['jobid']] ?? []]),
            'listAutoScaleVmGroups' => $answer(['count' => 1, 'autoscalevmgroup' => [['id' => 'g1', 'name' => 'web', 'state' => 'Enabled', 'minmembers' => 2, 'maxmembers' => 5, 'lbruleid' => 'lb1',
                'scaleuppolicies' => [['id' => 'p1', 'duration' => 120, 'conditions' => [['id' => 'c1', 'counterid' => 'cpu-1', 'relationaloperator' => 'GT', 'threshold' => 70]]]],
                'scaledownpolicies' => [['id' => 'p2', 'duration' => 300, 'conditions' => [['id' => 'c2', 'counterid' => 'cpu-1', 'relationaloperator' => 'LT', 'threshold' => 30]]]]]]]),
            'listVirtualMachines' => $answer(['count' => 1, 'virtualmachine' => [['id' => 'vm1', 'name' => 'autoScaleVm-web-1', 'state' => 'Running', 'nic' => [['ipaddress' => '10.1.1.20']]]]]),
            'listSSHKeyPairs' => $answer(['count' => 1, 'sshkeypair' => [['name' => 'portal-key-1']]]),
            default => isset($next[$command]) ? $answer(['jobid' => array_shift($next[$command])]) : $answer([]),
        };
    });
    $cloud = app(Connections::class)->for($connection);

    $id = $cloud->createAutoscaleGroup(new CreateAutoscaleGroup('web', 'z1', 'o1', 't1', 'n1', 'lb1', 2, 5, new AutoscaleRule('cpu', 'GT', 70, 120),
        new AutoscaleRule('cpu', 'LT', 30, 300), 'ssh-ed25519 AAAA laptop', 30));
    expect($id)->toBe('g1');
    $made = array_values(array_filter(array_column($commands, 0), static fn (string $c): bool => str_starts_with($c, 'create')));
    expect($made)->toBe(['createCondition', 'createAutoScalePolicy', 'createCondition', 'createAutoScalePolicy', 'createAutoScaleVmProfile', 'createAutoScaleVmGroup']);   // up, then down
    $sent = static fn (string $command): array => collect($commands)->first(fn ($c) => $c[0] === $command)[1] ?? [];
    expect($sent('createCondition'))->toMatchArray(['counterid' => 'cpu-1', 'relationaloperator' => 'GT', 'threshold' => '70'])
        ->and($sent('createAutoScalePolicy'))->toMatchArray(['action' => 'ScaleUp', 'conditionids' => 'c1', 'duration' => '120', 'quiettime' => '300'])
        ->and($sent('createAutoScaleVmProfile'))->toMatchArray(['zoneid' => 'z1', 'serviceofferingid' => 'o1', 'templateid' => 't1'])
        // The map, as CloudStack reads it (raw: PHP's own parsing mangles these keys).
        ->and(collect($commands)->first(fn ($c) => $c[0] === 'createAutoScaleVmProfile')[2])->toContain('otherdeployparams[0].name=networkids', 'otherdeployparams[0].value=n1',
            'otherdeployparams[1].name=keypairs', 'otherdeployparams[1].value=portal-', 'otherdeployparams[2].name=rootdisksize', 'otherdeployparams[2].value=30')
        ->and($sent('createAutoScaleVmGroup'))->toMatchArray(['lbruleid' => 'lb1', 'minmembers' => '2', 'maxmembers' => '5', 'scaleuppolicyids' => 'p1', 'scaledownpolicyids' => 'p2', 'vmprofileid' => 'prof1']);

    $group = $cloud->autoscaleGroup('g1');
    expect($group?->state)->toBe('enabled')->and($group?->scaleUp)->toEqual(new AutoscaleRule('cpu', 'GT', 70, 120))
        ->and($group?->scaleDown?->threshold)->toBe(30)->and($group?->members[0]->privateIp)->toBe('10.1.1.20');
});

it('keeps autoscale groups in the simulator: the minimum at once, members within the bounds, paused, changed, deleted with members', function (): void {
    app()->forgetInstance(SimulatedCloudStack::class);
    $sim = app(SimulatedCloudStack::class);
    app(SimulatedCatalog::class)->seed();
    $zone = DB::table('sim_zones')->value('id');
    $network = (string) Str::uuid7();
    DB::table('sim_networks')->insert(['id' => $network, 'zone_id' => $zone, 'offering_id' => DB::table('sim_network_offerings')->value('id'),
        'name' => 'web-net', 'cidr' => '10.1.1.0/24', 'gateway' => '10.1.1.1', 'state' => 'Implemented', 'source_nat_ip' => '103.21.58.77', 'created_at' => now(), 'updated_at' => now()]);
    $ip = $sim->sourceNatIpId($network);
    $lb = (string) Str::uuid7();
    DB::table('sim_load_balancers')->insert(['id' => $lb, 'public_ip_id' => $ip, 'name' => 'web', 'algorithm' => 'roundrobin', 'protocol' => 'tcp',
        'public_port' => 80, 'private_port' => 8080, 'state' => 'Active', 'created_at' => now(), 'updated_at' => now()]);

    $id = $sim->createAutoscaleGroup(new CreateAutoscaleGroup('web', (string) $zone, (string) DB::table('sim_compute_offerings')->value('id'), (string) DB::table('sim_templates')->value('id'), $network, $lb, 2, 4,
        new AutoscaleRule('cpu', 'GT', 70, 120), new AutoscaleRule('cpu', 'LT', 30, 300)));
    expect($sim->autoscaleGroup($id)?->members)->toHaveCount(2)
        ->and(DB::table('sim_load_balancer_members')->where('load_balancer_id', $lb)->count())->toBe(2);
    expect($sim->simulateAutoscaleMembers($id, 9))->toBe(['from' => 2, 'to' => 4]);   // never past the maximum
    $sim->setAutoscaleGroupEnabled($id, false);
    $sim->updateAutoscaleGroup($id, 1, 3, new AutoscaleRule('memory', 'GT', 80, 60), new AutoscaleRule('memory', 'LT', 20, 600));
    $group = $sim->autoscaleGroup($id);
    expect($group?->state)->toBe('disabled')->and($group?->members)->toHaveCount(3)->and($group?->scaleUp)->toEqual(new AutoscaleRule('memory', 'GT', 80, 60));
    $sim->deleteAutoscaleGroup($id);
    expect($sim->autoscaleGroup($id))->toBeNull()
        ->and(DB::table('sim_virtual_machines')->where('autoscale_group_id', $id)->where('state', '!=', 'Destroyed')->count())->toBe(0);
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

it('changes a rule\'s metric by replacing its condition (CloudStack cannot change a counter), disabled meanwhile', function (): void {
    $connection = Connection::query()->create(['provider_id' => Provider::query()->where('code', 'cloudstack')->value('id'), 'name' => 'QA', 'code' => 'qa-as2',
        'endpoint' => 'https://cs.test/client/api', 'credentials' => ['api_key' => 'KEY', 'secret_key' => 'SECRET'], 'parent_domain_id' => 'dom-1', 'services' => ['virtual_machines']])->load('provider');
    $commands = [];
    Http::fake(function (Request $r) use (&$commands) {
        parse_str((string) parse_url($r->url(), PHP_URL_QUERY), $q);
        $params = [...$q, ...$r->data()];
        $command = (string) ($params['command'] ?? '');
        $commands[] = [$command, $params];
        $answer = fn (array $content) => Http::response([strtolower($command).'response' => $content]);

        return match ($command) {
            'listCounters' => $answer(['count' => 2, 'counter' => [['id' => 'cpu-1', 'source' => 'CPU'], ['id' => 'mem-1', 'source' => 'MEMORY']]]),
            'listAutoScaleVmGroups' => $answer(['count' => 1, 'autoscalevmgroup' => [['id' => 'g1', 'state' => 'Enabled',
                'scaleuppolicies' => [['id' => 'p1', 'conditions' => [['id' => 'c1', 'counterid' => 'cpu-1']]]], 'scaledownpolicies' => [['id' => 'p2', 'conditions' => [['id' => 'c2', 'counterid' => 'cpu-1']]]]]]]),
            'createCondition' => $answer(['jobid' => 'j-new']),
            'queryAsyncJobResult' => $answer(['jobstatus' => 1, 'jobresult' => $params['jobid'] === 'j-new' ? ['condition' => ['id' => 'c9']] : []]),
            default => $answer(['jobid' => 'j-'.$command]),
        };
    });
    app(Connections::class)->for($connection)->updateAutoscaleGroup('g1', 1, 3, new AutoscaleRule('memory', 'GT', 85, 180), new AutoscaleRule('cpu', 'LT', 15, 360));
    $names = array_values(array_filter(array_column($commands, 0), static fn (string $c): bool => ! in_array($c, ['queryAsyncJobResult', 'listCounters', 'listAutoScaleVmGroups'], true)));
    expect($names)->toBe(['disableAutoScaleVmGroup', 'createCondition', 'updateAutoScalePolicy', 'deleteCondition', 'updateCondition', 'updateAutoScalePolicy', 'updateAutoScaleVmGroup', 'enableAutoScaleVmGroup']);
    $sent = collect($commands);
    expect($sent->first(fn ($c) => $c[0] === 'createCondition')[1])->toMatchArray(['counterid' => 'mem-1', 'relationaloperator' => 'GT', 'threshold' => '85'])
        ->and($sent->first(fn ($c) => $c[0] === 'updateAutoScalePolicy')[1])->toMatchArray(['id' => 'p1', 'conditionids' => 'c9', 'duration' => '180'])
        ->and($sent->first(fn ($c) => $c[0] === 'deleteCondition')[1])->toMatchArray(['id' => 'c1']);
});
