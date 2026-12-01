<?php

declare(strict_types=1);

namespace Modules\Infrastructure\Contracts;

/**
 * A running machine's figures as CloudStack's listVirtualMachinesMetrics reports them: CPU and memory now; disk and
 * network as counters in KB since the machine booted (a reboot resets them), so a rate needs two readings.
 */
final readonly class VirtualMachineMetrics
{
    public function __construct(
        /** cpuused */
        public float $cpuUsedPercent,
        /** memorykbs: memory given to the machine */
        public int $memoryKbs,
        /** memoryintfreekbs: memory the guest reports free */
        public int $memoryFreeKbs,
        /** diskkbsread, diskkbswrite */
        public int $diskKbsRead,
        public int $diskKbsWrite,
        /** networkkbsread (received), networkkbswrite (sent) */
        public int $networkKbsRead,
        public int $networkKbsWrite,
        /** The ROOT volume's physicalsize (space in use on thin storage), null when the provider doesn't say. */
        public ?int $rootDiskUsedBytes,
    ) {}
}
