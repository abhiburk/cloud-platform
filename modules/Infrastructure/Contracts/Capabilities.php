<?php

declare(strict_types=1);

namespace Modules\Infrastructure\Contracts;

/**
 * What a cloud supports, so the admin asks only for what fits (ADMIN_PLAN §3): how sizes and storage are expressed,
 * whether images are per place, which network kinds exist, and machine features.
 */
final readonly class Capabilities
{
    /**
     * @param  'offerings'|'flavors'|'per_machine'  $sizes  CloudStack compute offerings, OpenStack flavors, Proxmox CPU/RAM per machine
     * @param  'disk_offerings'|'volume_types'|'storages'  $storage
     * @param  list<string>  $networkKinds  e.g. isolated, vpc
     */
    public function __construct(
        public string $sizes,
        public string $storage,
        public bool $imagesPerPlace,
        public array $networkKinds,
        public bool $machineSnapshots,
        public bool $resizeWhileRunning,
    ) {}

    /** @return list<array{0: string, 1: bool}> label and whether it is supported, for the admin */
    public function describe(): array
    {
        return [
            [match ($this->sizes) {
                'offerings' => 'Sizes: compute offerings', 'flavors' => 'Sizes: flavors', default => 'Sizes: CPU and memory per machine'
            }, true],
            [match ($this->storage) {
                'disk_offerings' => 'Storage: disk offerings', 'volume_types' => 'Storage: volume types', default => 'Storage: storages'
            }, true],
            [$this->imagesPerPlace ? 'Images per zone' : 'Images shared by all places', true],
            ['Networks: '.($this->networkKinds === [] ? 'none' : implode(', ', $this->networkKinds)), $this->networkKinds !== []],
            ['Machine snapshots', $this->machineSnapshots],
            ['Resize while running', $this->resizeWhileRunning],
        ];
    }
}
