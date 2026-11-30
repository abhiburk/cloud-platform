<?php

declare(strict_types=1);

namespace Modules\Infrastructure\Contracts;

final readonly class Template
{
    public function __construct(public string $id, public string $name, public string $osFamily, public int $minDiskGb) {}
}
