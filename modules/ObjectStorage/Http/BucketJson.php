<?php

declare(strict_types=1);

namespace Modules\ObjectStorage\Http;

use Modules\ObjectStorage\Domain\Bucket;

/** A bucket as the API shows it (docs/OBJECT_STORAGE.md); never its keys (POST …/credentials). */
final class BucketJson
{
    /** @return array<string, mixed> */
    public static function of(Bucket $b): array
    {
        return [
            'object' => 'bucket',
            'id' => $b->id,
            'name' => $b->name,
            /** creating, ready, deleted, failed */
            'status' => $b->status,
            'busy' => $b->status === 'creating',
            'region' => ['id' => $b->region_id, 'name' => $b->region->name ?? null, 'country_code' => $b->region->country_code ?? null],
            'project_id' => $b->project_id,
            /** The S3 endpoint, and the bucket's own address. */
            'endpoint' => $b->endpoint(),
            'url' => $b->url,
            'size_bytes' => $b->size_bytes,
            'size_read_at' => $b->size_read_at?->toIso8601ZuluString(),
            'quota_gb' => $b->quota_gb,
            /** private, or public (anyone can read its objects) */
            'policy' => $b->policy,
            'versioning' => $b->versioning,
            'failure_message' => $b->failure_message,
            'created_at' => $b->created_at->toIso8601ZuluString(),
            'ready_at' => $b->ready_at?->toIso8601ZuluString(),
        ];
    }
}
