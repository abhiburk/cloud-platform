<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Modules\Infrastructure\Contracts\CloudProvider;
use Modules\Infrastructure\Contracts\DeployVirtualMachine;
use Modules\Infrastructure\Contracts\ProviderError;
use Modules\Infrastructure\Simulated\SimulatedCatalog;
use Modules\Infrastructure\Simulated\SimulatedCloudStack;

/* The simulated CloudStack: async jobs that finish after a delay, real state rules, and injected failures. */

beforeEach(function (): void {
    config(['infrastructure.simulated.job_seconds' => 8]);
    app()->forgetInstance(SimulatedCloudStack::class);
    app(SimulatedCatalog::class)->seed();
    app(SimulatedCatalog::class)->seed();   // idempotent
    $this->cloud = app(CloudProvider::class);
    $this->freezeTime();
});

function deploy(CloudProvider $cloud, string $name = 'web-prod-01'): array
{
    $zone = $cloud->zones()[0];
    $job = $cloud->deployVirtualMachine(new DeployVirtualMachine($name, $zone->id, $cloud->templates($zone->id)[0]->id, collect($cloud->computeOfferings())->firstWhere('code', 'basic')->id));

    return [$job, $zone];
}

it('offers the seeded zones, templates and sizes once', function (): void {
    expect(array_map(fn ($z) => $z->code, $this->cloud->zones()))->toBe(['in-mum-1', 'in-pnq-1'])
        ->and($this->cloud->templates($this->cloud->zones()[0]->id))->toHaveCount(4)
        ->and(collect($this->cloud->computeOfferings())->map(fn ($o) => [$o->code, $o->cpu, $o->memoryMb, $o->diskGb])->keyBy(0)->only(['basic', 'c2-4'])->values()->all())
        ->toBe([['basic', 2, 4096, 40], ['c2-4', 2, 4096, 0]]);   // legacy with a disk, and CPU + memory only
});

it('deploys asynchronously: Starting until the job finishes, then Running with addresses', function (): void {
    [$job] = deploy($this->cloud);
    expect($job->status)->toBe('pending')->and($this->cloud->virtualMachine($job->virtualMachineId)->state)->toBe('Starting');

    $this->travel(7)->seconds();
    expect($this->cloud->job($job->id)->isFinished())->toBeFalse();

    $this->travel(1)->seconds();
    $vm = $this->cloud->virtualMachine($job->virtualMachineId);
    expect($this->cloud->job($job->id)->status)->toBe('succeeded')
        ->and($vm->state)->toBe('Running')
        ->and($vm->publicIp)->toBeNull()   // a public IP comes by static NAT (below)
        ->and($vm->privateIp)->toStartWith('10.20.');
});

it('stops, starts and destroys following CloudStack state rules', function (): void {
    [$deploy] = deploy($this->cloud);
    $id = $deploy->virtualMachineId;
    expect(fn () => $this->cloud->startVirtualMachine($id))->toThrow(ProviderError::class, 'Cannot start a machine that is Starting.');
    $this->travel(8)->seconds();

    $this->cloud->stopVirtualMachine($id);
    expect($this->cloud->virtualMachine($id)->state)->toBe('Stopping');
    $this->travel(8)->seconds();
    expect($this->cloud->virtualMachine($id)->state)->toBe('Stopped');

    $this->cloud->startVirtualMachine($id);
    $this->travel(8)->seconds();
    expect($this->cloud->virtualMachine($id)->state)->toBe('Running');

    $destroy = $this->cloud->destroyVirtualMachine($id);
    $this->travel(8)->seconds();
    expect($this->cloud->job($destroy->id)->status)->toBe('succeeded')
        ->and($this->cloud->virtualMachine($id)->state)->toBe('Destroyed');
});

it('acquires public IPs on isolated networks, points one at one machine by static NAT, filters it, and frees it on release', function (): void {
    $zone = $this->cloud->zones()[0];
    $offering = DB::table('sim_network_offerings')->where('code', 'isolated-standard')->value('id');
    $net = $this->cloud->createNetwork('web', $zone->id, $offering, '10.5.0.0/24');
    $other = $this->cloud->createNetwork('db', $zone->id, $offering, '10.6.0.0/24');
    $deploy = fn (string $name, string $network) => $this->cloud->deployVirtualMachine(new DeployVirtualMachine($name, $zone->id, $this->cloud->templates($zone->id)[0]->id,
        collect($this->cloud->computeOfferings())->firstWhere('code', 'basic')->id, networkId: $network))->virtualMachineId;
    $vm = $deploy('web-1', $net->id);
    $elsewhere = $deploy('db-1', $other->id);
    $this->travel(8)->seconds();

    $job = $this->cloud->acquirePublicIp($net->id);
    expect($this->cloud->publicIp($job->resourceId)->state)->toBe('Allocating');
    expect(fn () => $this->cloud->enableStaticNat($job->resourceId, $vm, $net->id))->toThrow(ProviderError::class, 'not allocated');
    $this->travel(8)->seconds();
    $ip = $this->cloud->publicIp($job->resourceId);
    expect($ip->state)->toBe('Allocated')->and($ip->address)->toStartWith('103.21.58.');

    // Static NAT: the machine must be on the IP's network; one machine per IP.
    expect(fn () => $this->cloud->enableStaticNat($ip->id, $elsewhere, $net->id))->toThrow(ProviderError::class, 'IP\'s network');
    $this->cloud->enableStaticNat($ip->id, $vm, $net->id);
    expect($this->cloud->virtualMachine($vm)->publicIp)->toBe($ip->address)->and($this->cloud->publicIp($ip->id)->staticNatVirtualMachineId)->toBe($vm);
    expect(fn () => $this->cloud->enableStaticNat($ip->id, $vm, $net->id))->toThrow(ProviderError::class, 'already enabled');

    // Firewall rules are jobs; releasing the IP revokes them and frees the address.
    $rule = $this->cloud->createFirewallRule($ip->id, 'tcp', 22, 22, ['0.0.0.0/0']);
    $this->travel(8)->seconds();
    expect($this->cloud->job($rule->id)->status)->toBe('succeeded')->and(DB::table('sim_firewall_rules')->where('id', $rule->resourceId)->value('state'))->toBe('Active');
    $release = $this->cloud->releasePublicIp($ip->id);
    $this->travel(8)->seconds();
    expect($this->cloud->job($release->id)->status)->toBe('succeeded')->and($this->cloud->publicIp($ip->id)->state)->toBe('Released')
        ->and($this->cloud->virtualMachine($vm)->publicIp)->toBeNull()->and(DB::table('sim_firewall_rules')->where('id', $rule->resourceId)->value('state'))->toBe('Revoked');
    $again = $this->cloud->acquirePublicIp($net->id);
    expect($this->cloud->publicIp($again->resourceId)->address)->toBe($ip->address);   // handed out again
});

it('fails the next job on request, leaving the machine in the state CloudStack would', function (): void {
    app(SimulatedCloudStack::class)->failNext('deploy', 'Insufficient capacity in this zone.');
    [$job] = deploy($this->cloud);
    $this->travel(8)->seconds();

    $finished = $this->cloud->job($job->id);
    expect([$finished->status, $finished->error])->toBe(['failed', 'Insufficient capacity in this zone.'])
        ->and($this->cloud->virtualMachine($job->virtualMachineId)->state)->toBe('Error');

    // Only the next job fails.
    [$second] = deploy($this->cloud, 'web-prod-02');
    $this->travel(8)->seconds();
    expect($this->cloud->job($second->id)->status)->toBe('succeeded');
});

it('refuses unknown templates and machines', function (): void {
    $zone = $this->cloud->zones()[0];
    expect(fn () => $this->cloud->deployVirtualMachine(new DeployVirtualMachine('x', $zone->id, '01a00000-0000-7000-8000-000000000000', $this->cloud->computeOfferings()[0]->id)))
        ->toThrow(ProviderError::class)
        ->and(fn () => $this->cloud->stopVirtualMachine('01a00000-0000-7000-8000-000000000000'))->toThrow(ProviderError::class, 'Unknown virtual machine.');
});

it('gives a disk-less offering a ROOT volume of the asked size, kept with the machine and destroyed with it', function (): void {
    $cloud = $this->cloud;
    $zone = $cloud->zones()[0];
    $template = $cloud->templates($zone->id)[0];   // Ubuntu: 10 GB minimum
    $offering = collect($cloud->computeOfferings())->firstWhere('code', 'c2-4')->id;
    expect(fn () => $cloud->deployVirtualMachine(new DeployVirtualMachine('no-disk', $zone->id, $template->id, $offering)))->toThrow(ProviderError::class, 'boot disk size');
    expect(fn () => $cloud->deployVirtualMachine(new DeployVirtualMachine('tiny', $zone->id, $template->id, $offering, rootDiskGb: 5)))->toThrow(ProviderError::class, 'at least 10 GB');

    $job = $cloud->deployVirtualMachine(new DeployVirtualMachine('web-01', $zone->id, $template->id, $offering, rootDiskGb: 60));
    $this->travel(9)->seconds();
    $vm = $cloud->virtualMachine($job->virtualMachineId);
    $root = $cloud->volume((string) $vm->rootVolumeId);
    expect($vm->state)->toBe('Running')->and($root->sizeGb)->toBe(60)->and($root->deviceId)->toBe(0)->and($root->virtualMachineId)->toBe($vm->id);
    expect(fn () => $cloud->detachVolume($root->id))->toThrow(ProviderError::class, 'ROOT');

    $data = $cloud->createVolume('web-01-data', $zone->id, 20);
    $this->travel(9)->seconds();
    $cloud->attachVolume((string) $data->resourceId, $vm->id);
    $this->travel(9)->seconds();
    $cloud->destroyVirtualMachine($vm->id);
    $this->travel(9)->seconds();
    expect($cloud->virtualMachine($vm->id)->state)->toBe('Destroyed')
        ->and($cloud->volume($root->id)->state)->toBe('Destroy')                                  // the boot disk goes with it
        ->and($cloud->volume((string) $data->resourceId)->virtualMachineId)->toBeNull()          // the data disk stays, detached
        ->and($cloud->volume((string) $data->resourceId)->state)->toBe('Ready');
});
