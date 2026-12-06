<?php

declare(strict_types=1);

namespace Modules\Infrastructure\Contracts;

/** A machine an autoscale group made. */
final readonly class AutoscaleMember
{
    public function __construct(public string $id, public string $name, public string $state, public ?string $privateIp) {}
}
