<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Modules\Infrastructure\Application\Connections;
use Modules\Infrastructure\Contracts\CreateBucket;
use Modules\Infrastructure\Contracts\ProviderError;
use Modules\Infrastructure\Domain\Connection;
use Modules\Infrastructure\Domain\Provider;
use Modules\Infrastructure\Simulated\SimulatedCloudStack;

/* Object storage in the connector (docs/OBJECT_STORAGE.md step 1). */

it('asks CloudStack for buckets and keys, and sends create, update and delete as it expects', function (): void {
    $connection = Connection::query()->create(['provider_id' => Provider::query()->where('code', 'cloudstack')->value('id'), 'name' => 'QA', 'code' => 'qa-s3',
        'endpoint' => 'https://cs.test/client/api', 'credentials' => ['api_key' => 'KEY', 'secret_key' => 'SECRET'], 'parent_domain_id' => 'dom-1', 'services' => ['object_storage']])->load('provider');
    $bucket = ['id' => 'b1', 'name' => 'media', 'state' => 'Created', 'size' => 5368709120, 'quota' => 50, 'policy' => 'public', 'versioning' => true, 'encryption' => false,
        'objectlocking' => false, 'url' => 'https://s3.example.com/media', 'objectstorageid' => 'os1', 'accesskey' => 'AK1', 'usersecretkey' => 'SK1'];
    $answer = fn (string $command, array $content): array => [strtolower($command).'response' => $content];
    Http::fake(function (Request $r) use ($bucket, $answer) {
        $command = $r->data()['command'] ?? (function () use ($r): ?string {
            parse_str((string) parse_url($r->url(), PHP_URL_QUERY), $q);

            return $q['command'] ?? null;
        })();

        return Http::response(match ($command) {
            'listBuckets' => $answer('listBuckets', ['count' => 1, 'bucket' => [$bucket]]),
            'createBucket' => $answer('createBucket', ['id' => 'b2', 'jobid' => 'j1']),
            'updateBucket', 'deleteBucket' => $answer((string) $command, ['success' => true]),
            default => $answer((string) $command, []),
        });
    });
    $cloud = app(Connections::class)->for($connection);

    expect($cloud->bucket('b1'))->toMatchArray(['name' => 'media', 'sizeBytes' => 5368709120, 'quotaGb' => 50, 'policy' => 'public', 'versioning' => true, 'url' => 'https://s3.example.com/media'])
        ->and($cloud->bucketCredentials('b1'))->toBe(['access_key' => 'AK1', 'secret_key' => 'SK1']);
    $job = $cloud->createBucket(new CreateBucket('logs', 'os1', 10, 'private', true));
    expect([$job->id, $job->resourceId])->toBe(['j1', 'b2']);
    $cloud->updateBucket('b1', 100, 'private', false);
    $cloud->deleteBucket('b1');

    $sent = static function (string $command): array {
        foreach (Http::recorded() as [$r]) {
            $params = $r->data();
            parse_str((string) parse_url($r->url(), PHP_URL_QUERY), $q);
            $all = [...$q, ...$params];
            if (($all['command'] ?? null) === $command) {
                return $all;
            }
        }

        return [];
    };
    expect($sent('createBucket'))->toMatchArray(['name' => 'logs', 'objectstorageid' => 'os1', 'quota' => '10', 'policy' => 'private', 'versioning' => 'true'])
        ->and($sent('updateBucket'))->toMatchArray(['id' => 'b1', 'quota' => '100', 'policy' => 'private', 'versioning' => 'false'])
        ->and($sent('deleteBucket'))->toMatchArray(['id' => 'b1']);
});

it('keeps buckets in the simulator: created after the job, sized, its account\'s keys, deleted only empty', function (): void {
    config(['infrastructure.simulated.job_seconds' => 8]);
    app()->forgetInstance(SimulatedCloudStack::class);
    $sim = app(SimulatedCloudStack::class);
    $job = $sim->createBucket(new CreateBucket('media-01', 'os-minio-1', 20, 'public'));
    expect($sim->bucket((string) $job->resourceId)?->state)->toBe('Creating')
        ->and(fn () => $sim->createBucket(new CreateBucket('media-01', 'os-minio-1')))->toThrow(ProviderError::class);   // names are global
    $this->travel(9)->seconds();
    expect($sim->job($job->id)->status)->toBe('succeeded');
    $bucket = $sim->bucket((string) $job->resourceId);
    expect($bucket)->toMatchArray(['state' => 'Created', 'quotaGb' => 20, 'policy' => 'public', 'url' => 'https://s3.sim.local/media-01'])
        ->and($sim->bucketCredentials($bucket->id))->toHaveKeys(['access_key', 'secret_key']);

    $sim->simulateBucketSize($bucket->id, 3 * 1024 ** 3);
    $sim->updateBucket($bucket->id, 50, 'private');
    expect($sim->bucket($bucket->id))->toMatchArray(['sizeBytes' => 3 * 1024 ** 3, 'quotaGb' => 50, 'policy' => 'private'])
        ->and(fn () => $sim->deleteBucket($bucket->id))->toThrow(ProviderError::class, 'not empty');
    $sim->simulateBucketSize($bucket->id, 0);
    $sim->deleteBucket($bucket->id);
    expect($sim->bucket($bucket->id))->toBeNull();
});
