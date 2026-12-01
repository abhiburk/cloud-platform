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

    /** A new empty data disk in a zone; the job's resourceId is the volume. */
    public function createVolume(string $name, string $zoneId, int $sizeGb): AsyncJob;

    /** Attaches a detached volume to a machine in the same zone. */
    public function attachVolume(string $volumeId, string $virtualMachineId): AsyncJob;

    public function detachVolume(string $volumeId): AsyncJob;

    /** Deletes a detached volume and its data. */
    public function deleteVolume(string $volumeId): AsyncJob;

    public function volume(string $volumeId): ?Volume;

    /** The job's current state; a finished job has its result applied. */
    public function job(string $jobId): AsyncJob;
}
