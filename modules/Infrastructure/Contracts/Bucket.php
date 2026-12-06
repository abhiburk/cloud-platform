<?php

declare(strict_types=1);

namespace Modules\Infrastructure\Contracts;

/** An object storage bucket as the cloud reports it (docs/OBJECT_STORAGE.md). The account's keys are separate. */
final readonly class Bucket
{
    public function __construct(
        public string $id,
        public string $name,
        public string $state,
        public int $sizeBytes,
        public ?int $quotaGb,
        public string $policy,          // private | public
        public bool $versioning,
        public bool $encryption,
        public bool $objectLocking,
        public ?string $url,            // the S3 address of the bucket
        public ?string $objectStoreId,
    ) {}
}
