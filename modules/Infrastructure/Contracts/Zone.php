<?php

declare(strict_types=1);

namespace Modules\Infrastructure\Contracts;

final readonly class Zone
{
    public function __construct(public string $id, public string $code, public string $name) {}
}
