<?php

declare(strict_types=1);

namespace Modules\Infrastructure\Contracts;

/** A provider operation in flight: `pending`, then `succeeded` or `failed` (with the provider's message). */
final readonly class AsyncJob
{
    public function __construct(
        public string $id,
        public string $operation,
        public string $status,
        public ?string $virtualMachineId,
        public ?string $error = null,
        /** The volume the job works on (null for machine jobs). */
        public ?string $resourceId = null,
    ) {}

    public function isFinished(): bool
    {
        return $this->status !== 'pending';
    }
}
