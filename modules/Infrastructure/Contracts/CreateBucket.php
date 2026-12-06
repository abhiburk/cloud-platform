<?php

declare(strict_types=1);

namespace Modules\Infrastructure\Contracts;

/** A new bucket (docs/OBJECT_STORAGE.md). */
final readonly class CreateBucket
{
    public function __construct(
        public string $name,
        public string $objectStoreId,
        public ?int $quotaGb = null,
        public string $policy = 'private',
        public bool $versioning = false,
    ) {}
}
