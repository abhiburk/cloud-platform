<?php

declare(strict_types=1);

namespace Modules\ObjectStorage\Application;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Catalog\Domain\CloudService;
use Modules\Catalog\Domain\Region;
use Modules\Catalog\Domain\RegionService;
use Modules\Infrastructure\Application\Background;
use Modules\Infrastructure\Application\Connections;
use Modules\Infrastructure\Contracts\CloudProvider;
use Modules\Infrastructure\Contracts\CreateBucket;
use Modules\Infrastructure\Contracts\InventoryKind;
use Modules\Infrastructure\Contracts\ProviderError;
use Modules\ObjectStorage\Domain\Bucket;
use Modules\Organizations\Domain\Organization;
use Modules\Quotas\Application\Quotas;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Throwable;

/**
 * Customers' buckets (docs/OBJECT_STORAGE.md): made in the organization's own cloud account, in the region's object
 * store; kept in step with the cloud (the create job, then the size every hour); changed and deleted at once.
 */
final readonly class Buckets
{
    public const string SERVICE = 'object_storage';

    public function __construct(private Connections $connections, private Quotas $quotas) {}

    /** The object store a region's buckets go in: the one staff chose for the region, else the cloud's only one. */
    public function objectStore(Region $region): ?string
    {
        $chosen = RegionService::query()->where('region_id', $region->id)->where('service_key', self::SERVICE)->first()?->settings['object_store'] ?? null;
        if (is_string($chosen) && $chosen !== '') {
            return $chosen;
        }
        try {
            $stores = $this->connections->forRegion($region->id, self::SERVICE)->inventory(InventoryKind::ObjectStorage);
        } catch (Throwable) {
            return null;
        }

        return count($stores) === 1 ? $stores[0]->id : null;
    }

    /**
     * @param  array{name: string, region_id: string, quota_gb?: int|null, policy?: string, versioning?: bool, project_id: string}  $input
     */
    public function create(Organization $organization, User $user, array $input): Bucket
    {
        if (! CloudService::offered(self::SERVICE)) {
            throw ValidationException::withMessages(['region_id' => 'Object storage is not offered.']);
        }
        $region = Region::query()->offered()->find($input['region_id']) ?? throw ValidationException::withMessages(['region_id' => 'Choose one of the offered regions.']);
        $store = $this->objectStore($region) ?? throw ValidationException::withMessages(['region_id' => "Object storage isn't available in {$region->name}."]);
        $name = $input['name'];
        if (! preg_match(Bucket::NAME_RULE, $name)) {
            throw ValidationException::withMessages(['name' => 'Use 3 to 63 lowercase letters, digits and hyphens, starting and ending with a letter or digit.']);
        }

        $bucket = DB::transaction(function () use ($organization, $user, $input, $region, $store, $name): Bucket {
            Organization::query()->whereKey($organization->id)->lockForUpdate()->first();   // one order at a time
            $this->quotas->check($organization->id, $input['project_id'], $region->id, ['storage.buckets' => 1], 'name');
            if (Bucket::query()->where('organization_id', $organization->id)->where('name', $name)->whereNotIn('status', ['deleted', 'failed'])->exists()) {
                throw ValidationException::withMessages(['name' => 'You already have a bucket with this name.']);
            }

            return Bucket::query()->create(['organization_id' => $organization->id, 'project_id' => $input['project_id'], 'region_id' => $region->id, 'name' => $name,
                'status' => 'creating', 'object_store_id' => $store, 'quota_gb' => $input['quota_gb'] ?? null, 'policy' => ($input['policy'] ?? 'private') === 'public' ? 'public' : 'private',
                'versioning' => (bool) ($input['versioning'] ?? false), 'created_by' => $user->id]);
        });

        // Made after the response: the organization's cloud account may be made first.
        Background::run(function () use ($bucket, $region, $store): void {
            try {
                $cloud = $this->connections->forOrganization($region->id, self::SERVICE, $bucket->organization_id, $bucket->project_id);
                $job = $cloud->createBucket(new CreateBucket($bucket->name, $store, $bucket->quota_gb, $bucket->policy, $bucket->versioning));
                $bucket->forceFill(['provider_bucket_id' => $job->resourceId, 'provider_job_id' => $job->id,
                    'provider_account' => $this->connections->accountOf($region->id, self::SERVICE, $bucket->organization_id),
                    'provider_project' => $bucket->project_id === null ? null : $this->connections->projectOf($region->id, self::SERVICE, $bucket->project_id)])->save();
            } catch (Throwable $error) {
                if (! $error instanceof ProviderError) {
                    report($error);
                }
                // The object store refuses a name another customer has: say so plainly.
                $bucket->forceFill(['status' => 'failed', 'failure_message' => mb_substr($error->getMessage(), 0, 500)])->save();
            }
        });

        return $bucket;
    }

    /** Quota (GB, null: none), access, versioning: changed at once. */
    public function update(Bucket $bucket, ?int $quotaGb, string $policy, bool $versioning): Bucket
    {
        $bucket = $this->refresh($bucket);
        if ($bucket->status !== 'ready' || $bucket->provider_bucket_id === null) {
            throw new ConflictHttpException('The bucket can be changed once it is ready.');
        }
        try {
            $this->cloud($bucket)->updateBucket($bucket->provider_bucket_id, $quotaGb, $policy, $versioning);
        } catch (ProviderError $error) {
            throw new ConflictHttpException($error->getMessage());
        }
        $bucket->forceFill(['quota_gb' => $quotaGb, 'policy' => $policy, 'versioning' => $versioning])->save();

        return $bucket;
    }

    /** Deletes it (the cloud refuses a bucket that still holds objects). */
    public function delete(Bucket $bucket): Bucket
    {
        $bucket = $this->refresh($bucket);
        if ($bucket->provider_bucket_id === null || $bucket->status === 'failed') {
            $bucket->forceFill(['status' => 'deleted', 'deleted_at' => now()])->save();

            return $bucket;
        }
        if ($bucket->status !== 'ready') {
            throw new ConflictHttpException('The bucket can be deleted once it is ready.');
        }
        try {
            $this->cloud($bucket)->deleteBucket($bucket->provider_bucket_id);
        } catch (ProviderError $error) {
            throw new ConflictHttpException($error->getMessage());
        }
        $bucket->forceFill(['status' => 'deleted', 'deleted_at' => now()])->save();

        return $bucket;
    }

    /** @return array{endpoint: string|null, bucket: string, access_key: string, secret_key: string} the organization's S3 keys */
    public function credentials(Bucket $bucket): array
    {
        if ($bucket->status !== 'ready' || $bucket->provider_bucket_id === null) {
            throw new ConflictHttpException('The keys are available once the bucket is ready.');
        }
        $keys = $this->cloud($bucket)->bucketCredentials($bucket->provider_bucket_id) ?? throw new ConflictHttpException('The object store did not give the keys.');

        return ['endpoint' => $bucket->endpoint(), 'bucket' => $bucket->name, ...$keys];
    }

    /** Finishes the create job; then copies the size (at most every 50 minutes unless asked). */
    public function refresh(Bucket $bucket, bool $readSize = false): Bucket
    {
        if (in_array($bucket->status, ['deleted', 'failed'], true) || $bucket->provider_bucket_id === null) {
            return $bucket;
        }
        $cloud = $this->cloud($bucket);
        if ($bucket->provider_job_id !== null) {
            $job = $cloud->job($bucket->provider_job_id);
            if (! $job->isFinished()) {
                return $bucket;
            }
            if ($job->status !== 'succeeded') {
                $bucket->forceFill(['status' => 'failed', 'provider_job_id' => null, 'failure_message' => mb_substr((string) $job->error, 0, 500)])->save();

                return $bucket;
            }
            $bucket->forceFill(['status' => 'ready', 'provider_job_id' => null, 'ready_at' => now()])->save();
            $readSize = true;
        }
        if ($readSize || $bucket->size_read_at === null || $bucket->size_read_at->lt(now()->subMinutes(50))) {
            $remote = $cloud->bucket((string) $bucket->provider_bucket_id);
            if ($remote === null) {
                $bucket->forceFill(['status' => 'deleted', 'deleted_at' => $bucket->deleted_at ?? now()])->save();   // gone in the cloud

                return $bucket;
            }
            $bucket->forceFill(['size_bytes' => $remote->sizeBytes, 'size_read_at' => now(), 'url' => $remote->url ?? $bucket->url, 'quota_gb' => $remote->quotaGb,
                'policy' => $remote->policy === 'public' ? 'public' : 'private', 'versioning' => $remote->versioning])->save();
        }

        return $bucket;
    }

    /** @return int buckets looked at */
    public function refreshAll(bool $readSize = false): int
    {
        $buckets = Bucket::query()->whereIn('status', ['creating', 'ready'])->whereNotNull('provider_bucket_id')->limit(2000)->get();
        foreach ($buckets as $bucket) {
            try {
                $this->refresh($bucket, $readSize);
            } catch (Throwable $e) {
                if (! $e instanceof ProviderError) {
                    report($e);
                }
            }
        }

        return $buckets->count();
    }

    public function cloud(Bucket $bucket): CloudProvider
    {
        return $this->connections->forOwner($bucket->region_id, self::SERVICE, $bucket->organization_id, $bucket->provider_account, $bucket->provider_project);
    }
}
