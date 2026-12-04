<?php

declare(strict_types=1);

use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Modules\Infrastructure\Application\Connections;
use Modules\Infrastructure\CloudStack\CloudStackClient;
use Modules\Infrastructure\Contracts\DeployVirtualMachine;
use Modules\Infrastructure\Contracts\InventoryKind;
use Modules\Infrastructure\Contracts\ProviderError;
use Modules\Infrastructure\Contracts\PublicIp;
use Modules\Infrastructure\Contracts\VpnCustomerGateway;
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

it('acquires an IP on the network, points it at a machine, and adds ICMP and port rules as CloudStack expects', function (): void {
    Http::fake([
        'cs.test/*command=associateIpAddress*' => Http::response(answer('associateIpAddress', ['id' => 'ip-1', 'jobid' => 'job-ip'])),
        'cs.test/*command=listPublicIpAddresses*' => Http::response(answer('listPublicIpAddresses', ['count' => 1, 'publicipaddress' => [['id' => 'ip-1', 'ipaddress' => '203.0.113.9', 'state' => 'Allocated', 'isstaticnat' => true, 'virtualmachineid' => 'vm-1']]])),
        'cs.test/*command=enableStaticNat*' => Http::response(answer('enableStaticNat', ['success' => true])),
        'cs.test/*command=createFirewallRule*' => Http::response(answer('createFirewallRule', ['id' => 'fw-1', 'jobid' => 'job-fw'])),
        'cs.test/*command=disassociateIpAddress*' => Http::response(answer('disassociateIpAddress', ['jobid' => 'job-rel'])),
    ]);
    $cloud = app(Connections::class)->for($this->connection->refresh()->load('provider'));
    expect($cloud->acquirePublicIp('n1')->resourceId)->toBe('ip-1')
        ->and($cloud->publicIp('ip-1'))->toEqual(new PublicIp('ip-1', '203.0.113.9', 'Allocated', 'vm-1'));
    $cloud->enableStaticNat('ip-1', 'vm-1', 'n1');
    expect($cloud->createFirewallRule('ip-1', 'icmp', null, null, ['0.0.0.0/0'])->resourceId)->toBe('fw-1');
    $cloud->createFirewallRule('ip-1', 'tcp', 80, 443, ['203.0.113.0/24', '198.51.100.7/32']);
    expect($cloud->releasePublicIp('ip-1')->id)->toBe('job-rel');
    $q = fn (Request $r): array => (function () use ($r) {
        parse_str((string) parse_url($r->url(), PHP_URL_QUERY), $out);

        return $out;
    })();
    Http::assertSent(fn (Request $r): bool => ($q($r)['command'] ?? '') === 'enableStaticNat' && $q($r)['ipaddressid'] === 'ip-1' && $q($r)['virtualmachineid'] === 'vm-1' && $q($r)['networkid'] === 'n1');
    Http::assertSent(fn (Request $r): bool => ($q($r)['command'] ?? '') === 'createFirewallRule' && $q($r)['protocol'] === 'icmp' && $q($r)['icmptype'] === '-1' && ! isset($q($r)['startport']));
    Http::assertSent(fn (Request $r): bool => ($q($r)['command'] ?? '') === 'createFirewallRule' && $q($r)['protocol'] === 'tcp' && $q($r)['startport'] === '80' && $q($r)['endport'] === '443'
        && $q($r)['cidrlist'] === '203.0.113.0/24,198.51.100.7/32');
});

it('forwards public ports to a machine without opening the firewall itself', function (): void {
    Http::fake(['cs.test/*command=createPortForwardingRule*' => Http::response(answer('createPortForwardingRule', ['id' => 'pf-1', 'jobid' => 'job-pf']))]);
    $cloud = app(Connections::class)->for($this->connection->refresh()->load('provider'));
    expect($cloud->createPortForwardingRule('ip-1', 'tcp', 8080, 8081, 'vm-1', 80, 81)->resourceId)->toBe('pf-1');
    Http::assertSent(function (Request $r): bool {
        parse_str((string) parse_url($r->url(), PHP_URL_QUERY), $q);

        return $q['command'] === 'createPortForwardingRule' && $q['ipaddressid'] === 'ip-1' && $q['publicport'] === '8080' && $q['publicendport'] === '8081'
            && $q['privateport'] === '80' && $q['privateendport'] === '81' && $q['virtualmachineid'] === 'vm-1' && $q['openfirewall'] === 'false';
    });
});

it('creates load balancers on an IP and assigns machines to them', function (): void {
    Http::fake([
        'cs.test/*command=createLoadBalancerRule*' => Http::response(answer('createLoadBalancerRule', ['id' => 'lb-1', 'jobid' => 'job-lb'])),
        'cs.test/*command=assignToLoadBalancerRule*' => Http::response(answer('assignToLoadBalancerRule', ['jobid' => 'job-as'])),
    ]);
    $cloud = app(Connections::class)->for($this->connection->refresh()->load('provider'));
    expect($cloud->createLoadBalancer('ip-1', 'web', 'leastconn', 'tcp', 80, 8080)->resourceId)->toBe('lb-1');
    $cloud->assignToLoadBalancer('lb-1', ['vm-1', 'vm-2']);
    $q = function (Request $r): array {
        parse_str((string) parse_url($r->url(), PHP_URL_QUERY), $out);

        return $out;
    };
    Http::assertSent(fn (Request $r): bool => ($q($r)['command'] ?? '') === 'createLoadBalancerRule' && $q($r)['publicipid'] === 'ip-1' && $q($r)['algorithm'] === 'leastconn'
        && $q($r)['publicport'] === '80' && $q($r)['privateport'] === '8080' && $q($r)['openfirewall'] === 'false');
    Http::assertSent(fn (Request $r): bool => ($q($r)['command'] ?? '') === 'assignToLoadBalancerRule' && $q($r)['id'] === 'lb-1' && $q($r)['virtualmachineids'] === 'vm-1,vm-2');
});

it('writes network ACL rules as CloudStack expects and switches a tier to its list', function (): void {
    Http::fake([
        'cs.test/*command=createNetworkACL&*' => Http::response(answer('createNetworkACL', ['id' => 'acl-r1', 'jobid' => 'job-r'])),
        'cs.test/*command=replaceNetworkACLList*' => Http::response(answer('replaceNetworkACLList', ['jobid' => 'job-x'])),
    ]);
    $cloud = app(Connections::class)->for($this->connection->refresh()->load('provider'));
    expect($cloud->createNetworkAclRule('list-1', 1000, 'all', null, null, ['0.0.0.0/0'], 'allow', 'egress')->resourceId)->toBe('acl-r1');
    $cloud->createNetworkAclRule('list-1', 10, 'tcp', 443, null, ['10.10.2.0/24'], 'deny', 'ingress');
    expect($cloud->replaceNetworkAcl('tier-1', 'list-1')->resourceId)->toBe('tier-1');
    $q = function (Request $r): array {
        parse_str((string) parse_url($r->url(), PHP_URL_QUERY), $out);

        return $out;
    };
    Http::assertSent(fn (Request $r): bool => ($q($r)['command'] ?? '') === 'createNetworkACL' && $q($r)['protocol'] === 'all' && $q($r)['action'] === 'Allow' && $q($r)['traffictype'] === 'Egress' && ! isset($q($r)['startport']));
    Http::assertSent(fn (Request $r): bool => ($q($r)['command'] ?? '') === 'createNetworkACL' && ($q($r)['startport'] ?? null) === '443' && ($q($r)['endport'] ?? null) === '443' && $q($r)['action'] === 'Deny' && $q($r)['number'] === '10');
    Http::assertSent(fn (Request $r): bool => ($q($r)['command'] ?? '') === 'replaceNetworkACLList' && $q($r)['networkid'] === 'tier-1' && $q($r)['aclid'] === 'list-1');
});

it('attaches and detaches ISOs', function (): void {
    Http::fake([
        'cs.test/*command=attachIso*' => Http::response(answer('attachIso', ['jobid' => 'job-a'])),
        'cs.test/*command=detachIso*' => Http::response(answer('detachIso', ['jobid' => 'job-d'])),
    ]);
    $cloud = app(Connections::class)->for($this->connection->refresh()->load('provider'));
    expect($cloud->attachIso('iso-1', 'vm-1')->id)->toBe('job-a')->and($cloud->detachIso('vm-1')->id)->toBe('job-d');
    Http::assertSent(fn (Request $r): bool => str_contains($r->url(), 'command=attachIso') && str_contains($r->url(), 'id=iso-1') && str_contains($r->url(), 'virtualmachineid=vm-1'));
});

it('lists each ready ISO once, with the zones it is in', function (): void {
    Http::fake(['cs.test/*command=listIsos*' => Http::response(answer('listIsos', ['count' => 2, 'iso' => [
        ['id' => 'iso-1', 'name' => 'FreeBSD12', 'zonename' => 'Zone A', 'ostypename' => 'FreeBSD', 'bootable' => true],
        ['id' => 'iso-1', 'name' => 'FreeBSD12', 'zonename' => 'Zone B', 'ostypename' => 'FreeBSD', 'bootable' => true],
    ]]))]);
    $items = app(Connections::class)->for($this->connection->refresh()->load('provider'))->inventory(InventoryKind::Isos);
    expect($items)->toHaveCount(1)->and($items[0]->details['Zone'])->toBe('Zone A, Zone B');
    Http::assertSent(fn (Request $r): bool => str_contains($r->url(), 'command=listIsos') && str_contains($r->url(), 'isready=true'));
});

it('sets load balancer stickiness with its parameters, and removes it', function (): void {
    Http::fake([
        'cs.test/*command=createLBStickinessPolicy*' => Http::response(answer('createLBStickinessPolicy', ['jobid' => 'job-s', 'id' => 'pol-1'])),
        'cs.test/*command=deleteLBStickinessPolicy*' => Http::response(answer('deleteLBStickinessPolicy', ['jobid' => 'job-d'])),
    ]);
    $cloud = app(Connections::class)->for($this->connection->refresh()->load('provider'));
    expect($cloud->createStickinessPolicy('lb-1', 'AppCookie', 'web-sticky', ['cookie-name' => 'JSESSIONID', 'holdtime' => '3h'])->resourceId)->toBe('pol-1')
        ->and($cloud->deleteStickinessPolicy('pol-1')->id)->toBe('job-d');
    Http::assertSent(fn (Request $r): bool => str_contains($r->url(), 'command=createLBStickinessPolicy') && str_contains($r->url(), 'lbruleid=lb-1') && str_contains($r->url(), 'methodname=AppCookie')
        && str_contains(urldecode($r->url()), 'param[0].name=cookie-name') && str_contains(urldecode($r->url()), 'param[0].value=JSESSIONID') && str_contains(urldecode($r->url()), 'param[1].name=holdtime'));
});

it('turns off an IP\'s static NAT by a job', function (): void {
    Http::fake(['cs.test/*command=disableStaticNat*' => Http::response(answer('disableStaticNat', ['jobid' => 'job-n']))]);
    expect(app(Connections::class)->for($this->connection->refresh()->load('provider'))->disableStaticNat('ip-1')->id)->toBe('job-n');
    Http::assertSent(fn (Request $r): bool => str_contains($r->url(), 'command=disableStaticNat') && str_contains($r->url(), 'ipaddressid=ip-1'));
});

it('acquires a VPC\'s public IP on the VPC and names the tier in its rules', function (): void {
    Http::fake([
        'cs.test/*command=associateIpAddress*' => Http::response(answer('associateIpAddress', ['jobid' => 'job-a', 'id' => 'ip-9'])),
        'cs.test/*command=createPortForwardingRule*' => Http::response(answer('createPortForwardingRule', ['jobid' => 'job-p', 'id' => 'pf-1'])),
    ]);
    $cloud = app(Connections::class)->for($this->connection->refresh()->load('provider'));
    expect($cloud->acquireVpcPublicIp('vpc-1')->resourceId)->toBe('ip-9');
    $cloud->createPortForwardingRule('ip-9', 'tcp', 2222, 2222, 'vm-1', 22, 22, 'tier-1');
    Http::assertSent(fn (Request $r): bool => str_contains($r->url(), 'command=associateIpAddress') && str_contains($r->url(), 'vpcid=vpc-1') && ! str_contains($r->url(), 'networkid'));
    Http::assertSent(fn (Request $r): bool => str_contains($r->url(), 'command=createPortForwardingRule') && str_contains($r->url(), 'networkid=tier-1'));
});

it('deletes a VPC\'s ACL list and finds the built-in lists by name', function (): void {
    Http::fake([
        'cs.test/*command=deleteNetworkACLList*' => Http::response(answer('deleteNetworkACLList', ['jobid' => 'job-l'])),
        'cs.test/*command=listNetworkACLLists*' => Http::response(answer('listNetworkACLLists', ['count' => 1, 'networkacllist' => [['id' => 'acl-deny', 'name' => 'default_deny']]])),
    ]);
    $cloud = app(Connections::class)->for($this->connection->refresh()->load('provider'));
    expect($cloud->deleteNetworkAclList('acl-1')->id)->toBe('job-l')->and($cloud->defaultNetworkAclList('default_deny'))->toBe('acl-deny');
    Http::assertSent(fn (Request $r): bool => str_contains($r->url(), 'command=listNetworkACLLists') && str_contains($r->url(), 'name=default_deny'));
});

it('sets up site-to-site VPN as CloudStack expects, with the pre-shared key in a POST body', function (): void {
    Http::fake([
        'cs.test/*command=createVpnGateway*' => Http::response(answer('createVpnGateway', ['jobid' => 'job-g', 'id' => 'gw-1'])),
        'cs.test/*command=listVpnConnections*' => Http::response(answer('listVpnConnections', ['count' => 1, 'vpnconnection' => [['id' => 'c-1', 'state' => 'Connected']]])),
        'cs.test/*command=createVpnConnection*' => Http::response(answer('createVpnConnection', ['jobid' => 'job-c', 'id' => 'c-1'])),
        'cs.test/*' => Http::response(answer('createVpnCustomerGateway', ['jobid' => 'job-cg', 'id' => 'cg-1'])),
    ]);
    $cloud = app(Connections::class)->for($this->connection->refresh()->load('provider'));
    expect($cloud->createVpnGateway('vpc-1')->resourceId)->toBe('gw-1');
    $cloud->createVpnCustomerGateway(new VpnCustomerGateway('office', '203.0.113.10', ['192.168.10.0/24', '192.168.20.0/24'], 'a-long-secret', 'aes128-sha1;modp1536', 'aes128-sha1'));
    expect($cloud->createVpnConnection('gw-1', 'cg-1', true)->resourceId)->toBe('c-1')->and($cloud->vpnConnectionState('c-1'))->toBe('Connected');
    Http::assertSent(fn (Request $r): bool => $r->method() === 'POST' && ($r['command'] ?? null) === 'createVpnCustomerGateway' && $r['ipsecpsk'] === 'a-long-secret'
        && $r['cidrlist'] === '192.168.10.0/24,192.168.20.0/24' && $r['forceencap'] === 'false' && ! str_contains($r->url(), 'secret'));
    Http::assertSent(fn (Request $r): bool => str_contains($r->url(), 'command=createVpnConnection') && str_contains($r->url(), 'passive=true') && str_contains($r->url(), 's2scustomergatewayid=cg-1'));
});

it('creates a private gateway on an associated network and a static route through it', function (): void {
    Http::fake([
        'cs.test/*command=createPrivateGateway*' => Http::response(answer('createPrivateGateway', ['jobid' => 'job-p', 'id' => 'pg-1'])),
        'cs.test/*command=createStaticRoute*' => Http::response(answer('createStaticRoute', ['jobid' => 'job-r', 'id' => 'sr-1'])),
    ]);
    $cloud = app(Connections::class)->for($this->connection->refresh()->load('provider'));
    expect($cloud->createPrivateGateway('vpc-1', 'net-9', '172.20.0.10', '172.20.0.1', '255.255.255.0', true, null)->resourceId)->toBe('pg-1')
        ->and($cloud->createStaticRoute('pg-1', '192.168.50.0/24')->resourceId)->toBe('sr-1');
    Http::assertSent(fn (Request $r): bool => str_contains($r->url(), 'command=createPrivateGateway') && str_contains($r->url(), 'associatednetworkid=net-9') && str_contains($r->url(), 'sourcenatsupported=true') && ! str_contains($r->url(), 'aclid'));
    Http::assertSent(fn (Request $r): bool => str_contains($r->url(), 'command=createStaticRoute') && str_contains($r->url(), 'gatewayid=pg-1') && str_contains(urldecode($r->url()), 'cidr=192.168.50.0/24'));
});

it('sends an ACL rule\'s ICMP type, code and reason', function (): void {
    Http::fake(['cs.test/*command=createNetworkACL*' => Http::response(answer('createNetworkACL', ['jobid' => 'job-a', 'id' => 'r-1']))]);
    app(Connections::class)->for($this->connection->refresh()->load('provider'))->createNetworkAclRule('acl-1', 20, 'icmp', null, null, ['0.0.0.0/0'], 'allow', 'ingress', 8, 0, 'Ping');
    Http::assertSent(fn (Request $r): bool => str_contains($r->url(), 'command=createNetworkACL') && str_contains($r->url(), 'icmptype=8') && str_contains($r->url(), 'icmpcode=0') && str_contains($r->url(), 'reason=Ping'));
});

it('makes an organization\'s account without personal details, and names it as the owner of what it creates', function (): void {
    Http::fake(function (Request $r) {
        parse_str((string) parse_url($r->url(), PHP_URL_QUERY), $query);
        $command = $query['command'] ?? $r['command'] ?? '';

        return Http::response(answer($command, match ($command) {
            'listAccounts' => ['count' => 0],
            'listServiceOfferings' => ['count' => 1, 'serviceoffering' => [['id' => 'so-1', 'cpunumber' => 1, 'memory' => 1024, 'cpuspeed' => 1000]]],
            'deployVirtualMachine' => ['jobid' => 'job-d', 'id' => 'vm-1'],
            'startVirtualMachine' => ['jobid' => 'job-s'],
            default => ['account' => ['id' => 'a-1', 'name' => 'org-abc']],
        }));
    });
    $cloud = app(Connections::class)->for($this->connection->refresh()->load('provider'));
    expect($cloud->ensureAccount('org-abc'))->toBe('org-abc');
    Http::assertSent(fn (Request $r): bool => $r->method() === 'POST' && ($r['command'] ?? null) === 'createAccount' && $r['account'] === 'org-abc' && $r['accounttype'] === '0'
        && $r['email'] === 'org-abc@accounts.invalid' && $r['firstname'] === 'Organization');
    $owned = $cloud->forAccount('org-abc');
    $owned->deployVirtualMachine(new DeployVirtualMachine('web', 'zone-1', 'tpl-1', 'so-1'));
    $owned->startVirtualMachine('vm-1');
    Http::assertSent(fn (Request $r): bool => $r->method() === 'POST' && ($r['command'] ?? null) === 'deployVirtualMachine' && $r['account'] === 'org-abc' && ($r['domainid'] ?? '') !== '');
    Http::assertSent(fn (Request $r): bool => str_contains($r->url(), 'command=startVirtualMachine') && ! str_contains($r->url(), 'account='));
});

it('deploys with the SSH key as a key pair of the account, reusing one CloudStack already has, and resets it', function (): void {
    $registered = false;
    Http::fake(function (Request $r) use (&$registered) {
        parse_str((string) parse_url($r->url(), PHP_URL_QUERY), $query);
        $q = [...$query, ...$r->data()];

        return Http::response(answer($q['command'] ?? '', match ($q['command'] ?? '') {
            'listSSHKeyPairs' => isset($q['fingerprint']) ? ['count' => 1, 'sshkeypair' => [['name' => 'laptop-old']]] : ['count' => 0],
            'registerSSHKeyPair' => $registered ? ['errortext' => 'A key pair with the same public key already exists', 'errorcode' => 431] : (($registered = true) ? ['keypair' => ['name' => $q['name']]] : []),
            default => ['jobid' => 'job-1', 'id' => 'vm-1'],
        }), ($q['command'] ?? '') === 'registerSSHKeyPair' && $registered && isset($q['name']) && str_ends_with((string) $q['name'], 'x') ? 431 : 200);
    });
    $cloud = app(Connections::class)->for($this->connection->refresh()->load('provider'))->forAccount('org-abc');
    $key = 'ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIIFfv/oHqPFRNCjeMmXpH9L9xcvNk5kHVo7vJHVttbqU me@laptop';
    $cloud->deployVirtualMachine(new DeployVirtualMachine('Web 1', 'z1', 't1', 'so1', sshPublicKey: $key, networkId: 'n1'));
    Http::assertSent(fn (Request $r): bool => ($r['command'] ?? null) === 'registerSSHKeyPair' && $r['account'] === 'org-abc' && str_starts_with((string) $r['name'], 'portal-'));
    Http::assertSent(fn (Request $r): bool => ($r['command'] ?? null) === 'deployVirtualMachine' && str_starts_with((string) $r['keypairs'], 'portal-'));
    // Registered before under another name: found by its fingerprint.
    $cloud->resetSshKey('vm-1', $key);
    Http::assertSent(fn (Request $r): bool => str_contains($r->url(), 'command=listSSHKeyPairs') && str_contains($r->url(), 'fingerprint='));
    Http::assertSent(fn (Request $r): bool => str_contains($r->url(), 'command=resetSSHKeyForVirtualMachine') && str_contains($r->url(), 'keypairs=laptop-old') && str_contains($r->url(), 'account=org-abc'));
});

it('signs values as CloudStack does: a cron expression\'s * stays as it is, ~ is encoded', function (): void {
    Http::fake(fn () => Http::response(answer('listVMSchedule', ['count' => 0])));
    app(Connections::class)->for($this->connection->refresh()->load('provider'));
    $client = new CloudStackClient(app(Factory::class), 'https://cs.test/client/api', 'key', 'secret');
    $client->call('listVMSchedule', ['keyword' => '0 20 * * 1-5~x']);
    Http::assertSent(function (Request $r): bool {
        $query = (string) parse_url($r->url(), PHP_URL_QUERY);
        [$signed, $signature] = explode('&signature=', $query);

        return str_contains($signed, 'keyword=0%2020%20*%20*%201-5%7Ex') && rawurldecode($signature) === base64_encode(hash_hmac('sha1', strtolower($signed), 'secret', true));
    });
});

it('makes the keys\' own account an admin of a project, and takes "already a member" as done', function (): void {
    $calls = 0;
    Http::fake(function (Request $r) use (&$calls) {
        parse_str((string) parse_url($r->url(), PHP_URL_QUERY), $q);

        return match ($q['command'] ?? '') {
            'listAccounts' => Http::response(answer('listAccounts', ['count' => 1, 'account' => [['name' => 'example', 'roletype' => 'DomainAdmin']]])),
            'addAccountToProject' => $calls++ === 0 ? Http::response(answer('addAccountToProject', ['jobid' => 'job-1']))
                : Http::response(answer('addAccountToProject', ['errortext' => 'Account example is already assigned to the project', 'errorcode' => 431]), 431),
            default => Http::response(answer('queryAsyncJobResult', ['jobstatus' => 1, 'cmd' => 'AddAccountToProjectCmd', 'jobresult' => []])),
        };
    });
    $cloud = app(Connections::class)->for($this->connection->refresh()->load('provider'));
    $cloud->joinProject('proj-1');
    $cloud->joinProject('proj-1');   // already a member
    Http::assertSent(fn (Request $r): bool => str_contains($r->url(), 'command=addAccountToProject') && str_contains($r->url(), 'account=example') && str_contains($r->url(), 'roletype=Admin'));
});

it('creates security groups, adds and finds their rules, and sets a machine\'s groups', function (): void {
    Http::fake(function (Request $r) {
        parse_str((string) parse_url($r->url(), PHP_URL_QUERY), $q);

        return Http::response(answer($q['command'] ?? '', match ($q['command'] ?? '') {
            'createSecurityGroup' => ['securitygroup' => ['id' => 'sg-1']],
            'listSecurityGroups' => ['count' => 1, 'securitygroup' => [['id' => 'sg-1', 'ingressrule' => [['ruleid' => 'r-1', 'protocol' => 'tcp', 'startport' => 80, 'endport' => 443, 'cidr' => '0.0.0.0/0']]]]],
            default => ['jobid' => 'job-1'],
        }));
    });
    $cloud = app(Connections::class)->for($this->connection->refresh()->load('provider'))->forAccount('org-abc');
    expect($cloud->createSecurityGroup('web', 'HTTP in'))->toBe('sg-1');
    $cloud->addSecurityGroupRule('sg-1', 'ingress', 'tcp', 80, 443, '0.0.0.0/0');
    expect($cloud->securityGroupRuleId('sg-1', 'ingress', 'tcp', 80, 443, '0.0.0.0/0'))->toBe('r-1')
        ->and($cloud->securityGroupRuleId('sg-1', 'ingress', 'tcp', 22, null, '0.0.0.0/0'))->toBeNull();
    $cloud->removeSecurityGroupRule('egress', 'r-2');
    $cloud->setVmSecurityGroups('vm-1', ['sg-1', 'sg-2']);
    Http::assertSent(fn (Request $r): bool => str_contains($r->url(), 'command=createSecurityGroup') && str_contains($r->url(), 'account=org-abc'));
    Http::assertSent(fn (Request $r): bool => str_contains($r->url(), 'command=authorizeSecurityGroupIngress') && str_contains($r->url(), 'startport=80') && str_contains($r->url(), 'endport=443'));
    Http::assertSent(fn (Request $r): bool => str_contains($r->url(), 'command=revokeSecurityGroupEgress') && str_contains($r->url(), 'id=r-2'));
    Http::assertSent(fn (Request $r): bool => str_contains($r->url(), 'command=updateVirtualMachine') && str_contains($r->url(), 'securitygroupids=sg-1%2Csg-2'));
});

it('adds an egress rule from the network to destinations, and deletes it', function (): void {
    Http::fake(fn (Request $r) => Http::response(answer('createEgressFirewallRule', ['jobid' => 'job-1', 'id' => 'eg-1'])));
    $cloud = app(Connections::class)->for($this->connection->refresh()->load('provider'));
    expect($cloud->createEgressRule('net-1', 'tcp', 25, null, ['10.1.1.0/24'], ['0.0.0.0/0'])->resourceId)->toBe('eg-1');
    $cloud->createEgressRule('net-1', 'all', null, null, ['10.1.1.0/24'], []);
    $cloud->deleteEgressRule('eg-1');
    Http::assertSent(fn (Request $r): bool => str_contains($r->url(), 'command=createEgressFirewallRule') && str_contains($r->url(), 'startport=25') && str_contains($r->url(), 'endport=25')
        && str_contains($r->url(), 'destcidrlist=0.0.0.0%2F0') && str_contains($r->url(), 'cidrlist=10.1.1.0%2F24'));
    Http::assertSent(fn (Request $r): bool => str_contains($r->url(), 'command=createEgressFirewallRule') && str_contains($r->url(), 'protocol=all') && ! str_contains($r->url(), 'startport'));
    Http::assertSent(fn (Request $r): bool => str_contains($r->url(), 'command=deleteEgressFirewallRule') && str_contains($r->url(), 'id=eg-1'));
});

it('creates, updates and deletes VM schedules in CloudStack', function (): void {
    Http::fake(fn (Request $r) => Http::response(answer((string) ($r['command'] ?? ''), ['vmschedule' => ['id' => 'sch-1']])));
    $cloud = app(Connections::class)->for($this->connection->refresh()->load('provider'));
    expect($cloud->createVmSchedule('vm-1', 'STOP', '0 20 * * 1-5', 'Asia/Kolkata', '2026-12-07 20:00:00', null, true, 'Evenings off'))->toBe('sch-1');
    $cloud->updateVmSchedule('vm-1', 'sch-1', 'STOP', '0 21 * * 1-5', 'Asia/Kolkata', '2026-12-07 21:00:00', null, false, null);
    $cloud->deleteVmSchedule('vm-1', 'sch-1');
    Http::assertSent(fn (Request $r): bool => ($r['command'] ?? null) === 'createVMSchedule' && $r['virtualmachineid'] === 'vm-1' && $r['action'] === 'STOP' && $r['schedule'] === '0 20 * * 1-5'
        && $r['timezone'] === 'Asia/Kolkata' && $r['startdate'] === '2026-12-07 20:00:00' && $r['enabled'] === 'true');
    Http::assertSent(fn (Request $r): bool => ($r['command'] ?? null) === 'updateVMSchedule' && $r['id'] === 'sch-1' && $r['enabled'] === 'false' && ! isset($r['action']));
    Http::assertSent(fn (Request $r): bool => str_contains($r->url(), 'command=deleteVMSchedule') && str_contains($r->url(), 'id=sch-1'));
});

it('reads VM detail options and saves a machine\'s details whole', function (): void {
    Http::fake(function (Request $r) {
        parse_str((string) parse_url($r->url(), PHP_URL_QUERY), $query);
        $q = [...$query, ...$r->data()];

        return Http::response(answer($q['command'] ?? '', match ($q['command'] ?? '') {
            'listDetailOptions' => ['detailoptions' => ['details' => ['rootDiskController' => ['ide', 'scsi'], 'cpuOvercommitRatio' => []]]],
            'listVirtualMachines' => ['count' => 1, 'virtualmachine' => [['id' => 'vm-1', 'details' => ['rootDiskController' => 'ide', 'Message.ReservedCapacityFreed.Flag' => 'false']]]],
            default => ['virtualmachine' => ['id' => 'vm-1']],
        }));
    });
    $cloud = app(Connections::class)->for($this->connection->refresh()->load('provider'));
    expect($cloud->vmSettingOptions('vm-1'))->toBe(['cpuOvercommitRatio' => [], 'rootDiskController' => ['ide', 'scsi']])
        ->and($cloud->vmSettings('vm-1'))->toBe(['rootDiskController' => 'ide', 'Message.ReservedCapacityFreed.Flag' => 'false'])
        ->and(array_map(fn ($i) => $i->id, $cloud->inventory(InventoryKind::VmSettings, null)))->toBe(['cpuOvercommitRatio', 'rootDiskController']);
    $cloud->updateVmSettings('vm-1', ['rootDiskController' => 'scsi', 'Message.ReservedCapacityFreed.Flag' => 'false']);
    Http::assertSent(fn (Request $r): bool => ($r['command'] ?? null) === 'updateVirtualMachine' && $r['details[0].rootDiskController'] === 'scsi' && $r['details[0].Message.ReservedCapacityFreed.Flag'] === 'false');
});

it('reads a machine\'s NICs and adds, removes and switches the default one', function (): void {
    Http::fake(function (Request $r) {
        parse_str((string) parse_url($r->url(), PHP_URL_QUERY), $q);

        return Http::response(answer($q['command'] ?? '', match ($q['command'] ?? '') {
            'listVirtualMachines' => ['count' => 1, 'virtualmachine' => [['id' => 'vm-1', 'nic' => [
                ['id' => 'nic-2', 'networkid' => 'net-2', 'ipaddress' => '10.2.0.9', 'macaddress' => '02:00:00:00:00:02', 'isdefault' => false],
                ['id' => 'nic-1', 'networkid' => 'net-1', 'ipaddress' => '10.1.0.5', 'macaddress' => '02:00:00:00:00:01', 'isdefault' => true]]]]],
            default => ['jobid' => 'job-1'],
        }));
    });
    $cloud = app(Connections::class)->for($this->connection->refresh()->load('provider'));
    $nics = $cloud->nics('vm-1');
    expect($nics[0]->id)->toBe('nic-1')->and($nics[0]->isDefault)->toBeTrue()->and($nics[1]->ipAddress)->toBe('10.2.0.9');
    $cloud->addNic('vm-1', 'net-3', '10.3.0.7');
    $cloud->removeNic('vm-1', 'nic-2');
    $cloud->setDefaultNic('vm-1', 'nic-2');
    Http::assertSent(fn (Request $r): bool => str_contains($r->url(), 'command=addNicToVirtualMachine') && str_contains($r->url(), 'networkid=net-3') && str_contains($r->url(), 'ipaddress=10.3.0.7'));
    Http::assertSent(fn (Request $r): bool => str_contains($r->url(), 'command=removeNicFromVirtualMachine') && str_contains($r->url(), 'nicid=nic-2'));
    Http::assertSent(fn (Request $r): bool => str_contains($r->url(), 'command=updateDefaultNicForVirtualMachine') && str_contains($r->url(), 'nicid=nic-2'));
});

it('asks CloudStack for a console endpoint and returns its URL, or why not', function (): void {
    Http::fake(function (Request $r) {
        parse_str((string) parse_url($r->url(), PHP_URL_QUERY), $q);

        return Http::response(answer('createConsoleEndpoint', ($q['virtualmachineid'] ?? '') === 'vm-1'
            ? ['consoleendpoint' => ['success' => true, 'url' => 'https://cs.test/resource/noVNC/vnc.html?token=abc']]
            : ['consoleendpoint' => ['success' => false, 'details' => 'VM is not running']]));
    });
    $cloud = app(Connections::class)->for($this->connection->refresh()->load('provider'));
    expect($cloud->consoleUrl('vm-1', '203.0.113.9'))->toBe('https://cs.test/resource/noVNC/vnc.html?token=abc');
    Http::assertSent(fn (Request $r): bool => str_contains($r->url(), 'command=createConsoleEndpoint') && str_contains($r->url(), 'clientaddress=203.0.113.9'));
    expect(fn () => $cloud->consoleUrl('vm-2'))->toThrow(ProviderError::class, 'VM is not running');
});

it('reads an implemented isolated network\'s outbound address', function (): void {
    Http::fake(function (Request $r) {
        parse_str((string) parse_url($r->url(), PHP_URL_QUERY), $q);

        return Http::response(answer($q['command'] ?? '', match ($q['command'] ?? '') {
            'listNetworks' => ['count' => 1, 'network' => [['id' => 'net-1', 'name' => 'web', 'zoneid' => 'z1', 'networkofferingid' => 'o1', 'cidr' => '10.1.1.0/24', 'gateway' => '10.1.1.1', 'state' => 'Implemented', 'type' => 'Isolated']]],
            'listPublicIpAddresses' => ['count' => 1, 'publicipaddress' => [['id' => 'ip-1', 'ipaddress' => '203.0.113.7', 'issourcenat' => true]]],
            default => [],
        }));
    });
    expect(app(Connections::class)->for($this->connection->refresh()->load('provider'))->network('net-1')?->sourceNatIp)->toBe('203.0.113.7');
    Http::assertSent(fn (Request $r): bool => str_contains($r->url(), 'command=listPublicIpAddresses') && str_contains($r->url(), 'issourcenat=true'));
});

it('makes a project for the account, creates in it with projectid, and finds project resources by id', function (): void {
    $projects = 0;
    Http::fake(function (Request $r) use (&$projects) {
        parse_str((string) parse_url($r->url(), PHP_URL_QUERY), $query);
        $q = [...$query, ...$r->data()];
        $command = $q['command'] ?? '';

        return Http::response(answer($command, match ($command) {
            'listProjects' => $projects++ === 0 ? ['count' => 0] : ['count' => 1, 'project' => [['id' => 'proj-1', 'name' => 'p-abc']]],
            'createProject' => ['jobid' => 'job-p', 'id' => 'proj-1'],
            'queryAsyncJobResult' => ['jobstatus' => 1, 'cmd' => 'org.apache.cloudstack.api.command.user.project.CreateProjectCmd', 'jobresult' => []],
            'listVirtualMachines' => ($q['projectid'] ?? null) === '-1' ? ['count' => 1, 'virtualmachine' => [['id' => 'vm-1', 'name' => 'web', 'state' => 'Running', 'zoneid' => 'z1']]] : ['count' => 0],
            // A project network's addresses are listed only by that project (not -1), as CloudStack 4.21 does.
            'listNetworks' => ($q['projectid'] ?? null) === '-1' ? ['count' => 1, 'network' => [['id' => 'net-9', 'projectid' => 'proj-1']]] : ['count' => 0],
            'listPublicIpAddresses' => ($q['projectid'] ?? null) === 'proj-1' ? ['count' => 1, 'publicipaddress' => [['id' => 'snat-9', 'ipaddress' => '203.0.113.9', 'issourcenat' => true]]] : ['count' => 0],
            default => ['jobid' => 'job-1', 'id' => 'vm-1'],
        }));
    });
    $cloud = app(Connections::class)->for($this->connection->refresh()->load('provider'))->forAccount('org-abc');
    expect($cloud->ensureProject('p-abc', 'Staging'))->toBe('proj-1');
    $cloud->forProject('proj-1')->deployVirtualMachine(new DeployVirtualMachine('Web 1', 'z1', 't1', 'so1', networkId: 'n1'));
    expect(app(Connections::class)->for($this->connection)->virtualMachine('vm-1')?->id)->toBe('vm-1')
        ->and(app(Connections::class)->for($this->connection)->sourceNatIpId('net-9'))->toBe('snat-9');
    Http::assertSent(fn (Request $r): bool => str_contains($r->url(), 'command=createProject') && str_contains($r->url(), 'account=org-abc') && str_contains($r->url(), 'displaytext=Staging'));
    Http::assertSent(fn (Request $r): bool => ($r['command'] ?? null) === 'deployVirtualMachine' || str_contains($r->url(), 'command=deployVirtualMachine')
        ? str_contains($r->url().json_encode($r->data()), 'proj-1') && ! str_contains($r->url().json_encode($r->data()), 'org-abc') : false);
    Http::assertSent(fn (Request $r): bool => str_contains($r->url(), 'command=listVirtualMachines') && str_contains($r->url(), 'projectid=-1'));
    $cloud->renameProject('proj-1', 'staging-eu-abc', 'Staging EU');
    Http::assertSent(fn (Request $r): bool => str_contains($r->url(), 'command=updateProject') && str_contains($r->url(), 'name=staging-eu-abc') && str_contains($r->url(), 'id=proj-1'));
});

it('turns on remote access VPN on the source NAT address and adds VPN users for the account, password in the body', function (): void {
    Http::fake(function (Request $r) {
        parse_str((string) parse_url($r->url(), PHP_URL_QUERY), $query);
        $command = $query['command'] ?? $r['command'] ?? '';

        return Http::response(answer($command, match ($command) {
            'listPublicIpAddresses' => ['count' => 1, 'publicipaddress' => [['id' => 'snat-1', 'ipaddress' => '203.0.113.5', 'issourcenat' => true]]],
            'listRemoteAccessVpns' => ['count' => 1, 'remoteaccessvpn' => [['id' => 'v-1', 'presharedkey' => 'psk', 'iprange' => '10.1.2.2-10.1.2.8', 'publicip' => '203.0.113.5', 'state' => 'Running']]],
            default => ['jobid' => 'job-1', 'id' => 'x-1'],
        }));
    });
    $cloud = app(Connections::class)->for($this->connection->refresh()->load('provider'));
    expect($cloud->sourceNatIpId('net-1'))->toBe('snat-1');
    $cloud->createRemoteAccessVpn('snat-1', '10.1.2.1-10.1.2.8');
    expect($cloud->remoteAccessVpn('snat-1'))->toBe(['preshared_key' => 'psk', 'ip_range' => '10.1.2.2-10.1.2.8', 'public_ip' => '203.0.113.5', 'state' => 'Running']);
    $cloud->forAccount('org-abc')->addVpnUser('alice', 'a-strong-secret');
    Http::assertSent(fn (Request $r): bool => str_contains($r->url(), 'command=listPublicIpAddresses') && str_contains($r->url(), 'associatednetworkid=net-1') && str_contains($r->url(), 'issourcenat=true'));
    Http::assertSent(fn (Request $r): bool => str_contains($r->url(), 'command=createRemoteAccessVpn') && str_contains($r->url(), 'publicipid=snat-1'));
    Http::assertSent(fn (Request $r): bool => $r->method() === 'POST' && ($r['command'] ?? null) === 'addVpnUser' && $r['password'] === 'a-strong-secret' && $r['account'] === 'org-abc'
        && ! str_contains($r->url(), 'secret'));
});

it('creates a VPC without starting its router', function (): void {
    Http::fake(['cs.test/*command=createVPC*' => Http::response(answer('createVPC', ['jobid' => 'job-v', 'id' => 'vpc-1']))]);
    expect(app(Connections::class)->for($this->connection->refresh()->load('provider'))->createVpc('web', 'zone-1', 'vo-1', '10.10.0.0/16')->resourceId)->toBe('vpc-1');
    Http::assertSent(fn (Request $r): bool => str_contains($r->url(), 'command=createVPC') && str_contains($r->url(), 'start=false'));
});

it('assigns backup offerings, schedules them, and reads backups with their size', function (): void {
    Http::fake([
        'cs.test/*command=assignVirtualMachineToBackupOffering*' => Http::response(answer('assignVirtualMachineToBackupOffering', ['jobid' => 'job-b'])),
        'cs.test/*command=createBackupSchedule*' => Http::response(answer('createBackupSchedule', ['backupschedule' => ['id' => 's1']])),
        'cs.test/*command=listBackups*' => Http::response(answer('listBackups', ['count' => 1, 'backup' => [['id' => 'b1', 'status' => 'BackedUp', 'size' => 21474836480, 'date' => '2026-12-04T02:00:00+0000']]])),
    ]);
    $cloud = app(Connections::class)->for($this->connection->refresh()->load('provider'));
    expect($cloud->assignBackupOffering('vm-1', 'bo-1')->id)->toBe('job-b');
    $cloud->createBackupSchedule('vm-1', 'WEEKLY');
    expect($cloud->backups('vm-1')[0])->toMatchArray(['id' => 'b1', 'status' => 'BackedUp', 'sizeGb' => 20]);
    Http::assertSent(fn (Request $r): bool => str_contains($r->url(), 'command=createBackupSchedule') && str_contains($r->url(), 'intervaltype=WEEKLY') && str_contains($r->url(), 'timezone=UTC'));
});

it('needs the region\'s disk offering for volumes before creating a volume', function (): void {
    Http::fake();
    expect(fn () => app(Connections::class)->for($this->connection)->createVolume('data', 'z1', 10))
        ->toThrow(ProviderError::class, 'disk offering for volumes');
    Http::assertNothingSent();
});
