<?php

declare(strict_types=1);

namespace Modules\Infrastructure\Contracts;

/** A customer's template or ISO as the cloud reports it: ready once downloaded (or uploaded), with its size. */
final readonly class ImageStatus
{
    public function __construct(public string $id, public bool $ready, public string $status, public int $sizeGb, public bool $failed = false) {}
}
