<?php

declare(strict_types=1);

namespace Modules\Infrastructure\Contracts;

use DateTimeImmutable;

/** A machine backup in the cloud (CloudStack Backup and Recovery): BackedUp once taken, with its size. */
final readonly class Backup
{
    public function __construct(public string $id, public string $virtualMachineId, public string $status, public int $sizeGb, public DateTimeImmutable $takenAt) {}
}
