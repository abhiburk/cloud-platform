<?php

declare(strict_types=1);

namespace Modules\Infrastructure\Contracts;

/**
 * What the platform needs from a cloud (design pack §3: only the Infrastructure module talks to it). Mirrors
 * CloudStack's model: zones, templates, compute offerings and virtual machines, with every change running as an
 * asynchronous job the caller polls. The simulated CloudStack implements it first; the real adapter later.
 */
interface CloudProvider
{
    /** @return list<Zone> */
    public function zones(): array;

    /** @return list<Template> */
    public function templates(string $zoneId): array;

    /** @return list<ComputeOffering> */
    public function computeOfferings(): array;

    public function deployVirtualMachine(DeployVirtualMachine $request): AsyncJob;

    public function startVirtualMachine(string $virtualMachineId): AsyncJob;

    public function stopVirtualMachine(string $virtualMachineId, bool $forced = false): AsyncJob;

    public function rebootVirtualMachine(string $virtualMachineId): AsyncJob;

    public function destroyVirtualMachine(string $virtualMachineId): AsyncJob;

    public function virtualMachine(string $virtualMachineId): ?VirtualMachine;

    /** The job's current state; a finished job has its result applied. */
    public function job(string $jobId): AsyncJob;
}
