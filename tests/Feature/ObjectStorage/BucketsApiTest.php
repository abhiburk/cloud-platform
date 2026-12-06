<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Modules\Billing\Domain\BillingProfile;
use Modules\Catalog\Application\CatalogPublisher;
use Modules\Catalog\Domain\CloudService;
use Modules\Catalog\Domain\CloudServiceCharge;
use Modules\Catalog\Domain\Extra;
use Modules\Catalog\Domain\Region;
use Modules\Infrastructure\Domain\Connection;
use Modules\Infrastructure\Simulated\SimulatedCatalog;
use Modules\Infrastructure\Simulated\SimulatedCloudStack;
use Modules\ObjectStorage\Domain\Bucket;
use Modules\Quotas\Application\Quotas;

/* Object storage steps 2–3 (docs/OBJECT_STORAGE.md): buckets through the API, on the simulated cloud. */

beforeEach(function (): void {
    config(['cloudbill.key' => 'cbk_test_key', 'infrastructure.simulated.job_seconds' => 8]);
    app()->forgetInstance(SimulatedCloudStack::class);
    $this->respond = null;   // a test's own CloudBill answers (the first fake answers everything)
    Http::fake(fn (Request $request) => $this->respond !== null ? ($this->respond)($request) : (str_ends_with(parse_url($request->url(), PHP_URL_PATH) ?? '', '/readiness')
        ? Http::response(['data' => ['billing_account_id' => 'ba_1', 'ready_for_service' => true, 'reason' => null]]) : Http::response(['data' => []])));
    app(SimulatedCatalog::class)->seed();
    importCatalog();
    Connection::query()->where('code', 'sim')->update(['services' => [...Connection::query()->where('code', 'sim')->value('services'), 'object_storage']]);
    Region::query()->update(['is_enabled' => true]);
    CloudService::query()->update(['is_enabled' => true]);
    $this->region = Region::query()->firstOrFail();
    $this->owner = User::factory()->create()->fresh();
    $this->org = $this->actingAs($this->owner)->postJson('/api/v1/organizations', ['name' => 'Globex'])->json('data.id');
    BillingProfile::query()->create(['organization_id' => $this->org, 'setup_idempotency_key' => (string) Str::uuid(), 'currency' => 'INR', 'payment_model' => 'prepaid',
        'cloudbill_customer_id' => 'cus_1', 'cloudbill_billing_account_id' => 'ba_1', 'ready_for_service' => true, 'readiness_version' => 10]);
    $this->base = "/api/v1/organizations/{$this->org}/buckets";
});

it('makes a bucket in the object store, gives its keys, changes it, and deletes it only empty', function (): void {
    expect(collect($this->getJson("{$this->base}/options")->assertOk()->json('data.regions'))->pluck('id'))->toContain($this->region->id);

    $id = $this->postJson($this->base, ['name' => 'media-assets', 'region_id' => $this->region->id, 'quota_gb' => 50, 'policy' => 'public'])
        ->assertCreated()->assertJsonPath('data.status', 'creating')->json('data.id');
    $this->postJson($this->base, ['name' => 'Media_Assets', 'region_id' => $this->region->id, 'quota_gb' => 10])->assertUnprocessable()->assertJsonValidationErrors(['name']);
    $this->postJson($this->base, ['name' => 'media-assets', 'region_id' => $this->region->id, 'quota_gb' => 10])->assertUnprocessable()->assertJsonValidationErrors(['name' => 'already have']);
    $this->postJson("{$this->base}/{$id}/credentials")->assertConflict();   // not ready yet

    $this->travel(9)->seconds();
    $this->getJson("{$this->base}/{$id}")->assertOk()->assertJsonPath('data.status', 'ready')->assertJsonPath('data.endpoint', 'https://s3.sim.local')
        ->assertJsonPath('data.url', 'https://s3.sim.local/media-assets')->assertJsonPath('data.quota_gb', 50)->assertJsonPath('data.policy', 'public');
    $keys = $this->postJson("{$this->base}/{$id}/credentials")->assertOk()->json('data');
    expect($keys)->toMatchArray(['endpoint' => 'https://s3.sim.local', 'bucket' => 'media-assets'])->and($keys['access_key'])->toStartWith('SIM')->and(strlen($keys['secret_key']))->toBe(40);
    $this->getJson($this->base)->assertJsonMissingPath('data.0.secret_key');   // never in the list

    $this->putJson("{$this->base}/{$id}", ['quota_gb' => null, 'policy' => 'private', 'versioning' => true])->assertUnprocessable()->assertJsonValidationErrors(['quota_gb']);   // CloudStack needs a quota
    $this->putJson("{$this->base}/{$id}", ['quota_gb' => 80, 'policy' => 'private', 'versioning' => true])->assertOk()
        ->assertJsonPath('data.quota_gb', 80)->assertJsonPath('data.policy', 'private')->assertJsonPath('data.versioning', true);

    $bucket = Bucket::query()->findOrFail($id);
    app(SimulatedCloudStack::class)->simulateBucketSize((string) $bucket->provider_bucket_id, 2 * 1024 ** 3);
    $this->artisan('platform:buckets:sync', ['--sizes' => true])->assertSuccessful();
    $this->getJson("{$this->base}/{$id}")->assertJsonPath('data.size_bytes', 2 * 1024 ** 3);
    $this->deleteJson("{$this->base}/{$id}", ['confirm_name' => 'media-assets'])->assertConflict();   // still holds objects
    app(SimulatedCloudStack::class)->simulateBucketSize((string) $bucket->provider_bucket_id, 0);
    $this->deleteJson("{$this->base}/{$id}", ['confirm_name' => 'nope'])->assertUnprocessable();
    $this->deleteJson("{$this->base}/{$id}", ['confirm_name' => 'media-assets'])->assertOk()->assertJsonPath('data.status', 'deleted');
    // The name is free again.
    $this->postJson($this->base, ['name' => 'media-assets', 'region_id' => $this->region->id, 'quota_gb' => 10])->assertCreated();
});

it('keeps to the organization\'s bucket limit', function (): void {
    app(Quotas::class)->setOverride($this->org, 'storage.buckets', null, 1);
    $this->postJson($this->base, ['name' => 'ab', 'region_id' => $this->region->id, 'quota_gb' => 10])->assertUnprocessable()->assertJsonValidationErrors(['name']);   // 3 characters at least
    $this->postJson($this->base, ['name' => 'first', 'region_id' => $this->region->id, 'quota_gb' => 10])->assertCreated();
    $this->postJson($this->base, ['name' => 'second', 'region_id' => $this->region->id, 'quota_gb' => 10])->assertUnprocessable()->assertJsonValidationErrors(['name' => 'buckets']);
});

it('bills stored GB every hour the bucket exists, from when it is ready until it is deleted', function (): void {
    $this->sent = [];
    $this->respond = function (Request $request) {
        $path = (string) parse_url($request->url(), PHP_URL_PATH);
        if (preg_match('#/(resources|resource-events|usage-events)$#', $path)) {
            $this->sent = [...$this->sent, [basename($path), $request->data()]];
        }

        return match (true) {
            str_ends_with($path, '/readiness') => Http::response(['data' => ['billing_account_id' => 'ba_1', 'ready_for_service' => true, 'reason' => null]]),
            str_ends_with($path, '/pricing/quotes') => Http::response(['data' => ['currency' => 'INR', 'lines' => array_map(static fn ($i) => ['total' => ['amount' => bcmul('0.01', $i['quantity'], 2), 'currency' => 'INR']],
                $request['items']), 'totals' => ['total' => ['amount' => '0', 'currency' => 'INR']], 'commitments' => []]]),
            str_ends_with($path, '/resources') => Http::response(['data' => ['object' => 'billable_resource']], 201),
            str_ends_with($path, '/subscriptions') => Http::response(['data' => ['id' => 'sub_1']], 201),
            str_contains($path, '/resource-types/') => Http::response(['data' => ['object' => 'resource_type']]),
            (bool) preg_match('#/catalog/(services|meters)/[^/]+$#', $path) => Http::response(['data' => ['object' => 'catalog_item']]),
            $request->method() === 'GET' && str_ends_with($path, '/catalog/mappings') => Http::response(['data' => [], 'meta' => ['has_more' => false]]),
            str_ends_with($path, '/catalog/mappings') => Http::response(['data' => ['object' => 'catalog_mapping']], 201),
            default => Http::response(['data' => []]),
        };
    };
    $extra = Extra::query()->create(['kind' => 'cloud_unit', 'code' => 'object-gb', 'name' => 'Object storage', 'is_enabled' => true, 'cloudbill_meter' => 'storage.object.gb_hours']);
    CloudServiceCharge::query()->updateOrCreate(['service_key' => 'object_storage', 'unit' => 'gb'], ['extra_id' => $extra->id]);
    pricedInCloudBill(['cloud.storage.object']);
    expect($extra->offeringCode())->toBe('cloud.storage.object');
    $this->getJson("{$this->base}/options")->assertJsonPath('data.price.per_gb_hour.amount', '0.01')->assertJsonPath('data.price.per_gb_month.amount', '7.30');   // 730 hours

    $this->travelTo(now()->startOfHour()->addMinutes(10));
    $id = $this->postJson($this->base, ['name' => 'backups-01', 'region_id' => $this->region->id, 'quota_gb' => 10])->assertCreated()->json('data.id');
    $this->travel(9)->seconds();
    $this->getJson("{$this->base}/{$id}")->assertJsonPath('data.status', 'ready');
    $bucket = Bucket::query()->findOrFail($id);
    app(SimulatedCloudStack::class)->simulateBucketSize((string) $bucket->provider_bucket_id, (int) (2.5 * 1024 ** 3));
    $this->artisan('platform:buckets:sync', ['--sizes' => true])->assertSuccessful();

    // Three hours later: the bucket is registered once, and each whole hour it existed is 2.5 GB.
    $this->travel(3)->hours();
    $this->artisan('platform:buckets:bill')->assertSuccessful();
    $this->artisan('platform:buckets:bill')->assertSuccessful();   // nothing twice
    $usage = collect($this->sent)->where(0, 'usage-events')->pluck(1);
    expect(collect($this->sent)->where(0, 'resources')->count())->toBe(1)
        ->and($usage)->toHaveCount(3)->and($usage->pluck('quantity')->unique()->all())->toBe(['2.5'])
        ->and($usage->pluck('meter')->unique()->all())->toBe(['storage.object.gb_hours']);

    // Emptied and deleted: the hour it was deleted in still counts, then the resource ends.
    app(SimulatedCloudStack::class)->simulateBucketSize((string) $bucket->provider_bucket_id, 0);
    $this->artisan('platform:buckets:sync', ['--sizes' => true])->assertSuccessful();
    $this->deleteJson("{$this->base}/{$id}", ['confirm_name' => 'backups-01'])->assertOk();
    $this->travel(2)->hours();
    $this->artisan('platform:buckets:bill')->assertSuccessful();
    expect(collect($this->sent)->where(0, 'resource-events')->pluck(1)->pluck('type')->all())->toBe(['terminated'])
        ->and(collect($this->sent)->where(0, 'usage-events')->count())->toBe(3)   // empty since: nothing more
        ->and(Bucket::query()->findOrFail($id)->billing_ended_at)->not->toBeNull();
});

it('defines meters CloudBill accepts: only duration meters name a resource type', function (): void {
    foreach (CatalogPublisher::METERS as $code => [, , $aggregation, $resourceType]) {
        expect($aggregation === 'duration' || $resourceType === null)->toBeTrue("{$code}: a {$aggregation} meter can't name a resource type");
    }
});
