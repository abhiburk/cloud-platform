<?php

declare(strict_types=1);

namespace Modules\Infrastructure\Contracts;

/** CPU, memory and boot disk of a machine size. Prices are CloudBill's, never stored here. */
final readonly class ComputeOffering
{
    public function __construct(public string $id, public string $code, public string $name, public int $cpu, public int $memoryMb, public int $diskGb) {}
}
