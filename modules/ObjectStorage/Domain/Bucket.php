<?php

declare(strict_types=1);

namespace Modules\ObjectStorage\Domain;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Catalog\Domain\Region;

/**
 * A customer's object storage bucket (docs/OBJECT_STORAGE.md).
 *
 * @property string $id
 * @property string $organization_id
 * @property string|null $project_id
 * @property string $region_id
 * @property string $name
 * @property 'creating'|'ready'|'deleted'|'failed' $status
 * @property string|null $provider_bucket_id
 * @property string|null $provider_job_id
 * @property string|null $provider_account
 * @property string|null $provider_project
 * @property string|null $object_store_id
 * @property int|null $quota_gb
 * @property 'private'|'public' $policy
 * @property bool $versioning
 * @property int $size_bytes
 * @property CarbonImmutable|null $size_read_at
 * @property string|null $url
 * @property string|null $failure_message
 * @property string|null $created_by
 * @property CarbonImmutable|null $ready_at
 * @property CarbonImmutable|null $billed_at
 * @property CarbonImmutable|null $billed_through the hour billed up to (exclusive)
 * @property CarbonImmutable|null $billing_ended_at
 * @property CarbonImmutable|null $deleted_at
 * @property CarbonImmutable $created_at
 * @property-read Region $region
 */
final class Bucket extends Model
{
    use HasUuids;

    /** S3 bucket names: 3–63 lowercase letters, digits and hyphens, starting and ending with a letter or digit. */
    public const string NAME_RULE = '/^[a-z0-9][a-z0-9-]{1,61}[a-z0-9]$/';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['versioning' => 'boolean', 'quota_gb' => 'integer', 'size_bytes' => 'integer', 'size_read_at' => 'immutable_datetime', 'ready_at' => 'immutable_datetime',
            'billed_at' => 'immutable_datetime', 'billed_through' => 'immutable_datetime', 'billing_ended_at' => 'immutable_datetime', 'deleted_at' => 'immutable_datetime', 'created_at' => 'immutable_datetime'];
    }

    /** @return BelongsTo<Region, $this> */
    public function region(): BelongsTo
    {
        return $this->belongsTo(Region::class);
    }

    /** The S3 endpoint (the address without the bucket). */
    public function endpoint(): ?string
    {
        if ($this->url === null) {
            return null;
        }
        $parts = parse_url($this->url);

        return isset($parts['scheme'], $parts['host']) ? $parts['scheme'].'://'.$parts['host'].(isset($parts['port']) ? ':'.$parts['port'] : '') : null;
    }
}
