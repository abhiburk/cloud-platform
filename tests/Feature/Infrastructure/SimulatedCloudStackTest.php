<?php

declare(strict_types=1);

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
    $job = $cloud->deployVirtualMachine(new DeployVirtualMachine($name, $zone->id, $cloud->templates($zone->id)[0]->id, $cloud->computeOfferings()[1]->id));

    return [$job, $zone];
}

it('offers the seeded zones, templates and sizes once', function (): void {
    expect(array_map(fn ($z) => $z->code, $this->cloud->zones()))->toBe(['in-mum-1', 'in-pnq-1'])
        ->and($this->cloud->templates($this->cloud->zones()[0]->id))->toHaveCount(4)
        ->and(array_map(fn ($o) => [$o->code, $o->cpu, $o->memoryMb], $this->cloud->computeOfferings())[1])->toBe(['basic', 2, 4096]);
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
        ->and($vm->publicIp)->toBe('103.21.58.10')
        ->and($vm->privateIp)->toStartWith('10.20.');
});

it('stops, starts and destroys following CloudStack state rules, releasing the public IP', function (): void {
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
        ->and($this->cloud->virtualMachine($id)->state)->toBe('Destroyed')
        ->and($this->cloud->virtualMachine($id)->publicIp)->toBeNull();

    // The freed address is handed out again.
    [$next] = deploy($this->cloud, 'web-prod-02');
    expect($this->cloud->virtualMachine($next->virtualMachineId)->publicIp)->toBe('103.21.58.10');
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
