<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Modules\Billing\Domain\BillingProfile;
use Modules\Catalog\Domain\CloudService;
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
    Http::fake(fn (Request $request) => str_ends_with(parse_url($request->url(), PHP_URL_PATH) ?? '', '/readiness')
        ? Http::response(['data' => ['billing_account_id' => 'ba_1', 'ready_for_service' => true, 'reason' => null]]) : Http::response(['data' => []]));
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
    $this->postJson($this->base, ['name' => 'Media_Assets', 'region_id' => $this->region->id])->assertUnprocessable()->assertJsonValidationErrors(['name']);
    $this->postJson($this->base, ['name' => 'media-assets', 'region_id' => $this->region->id])->assertUnprocessable()->assertJsonValidationErrors(['name' => 'already have']);
    $this->postJson("{$this->base}/{$id}/credentials")->assertConflict();   // not ready yet

    $this->travel(9)->seconds();
    $this->getJson("{$this->base}/{$id}")->assertOk()->assertJsonPath('data.status', 'ready')->assertJsonPath('data.endpoint', 'https://s3.sim.local')
        ->assertJsonPath('data.url', 'https://s3.sim.local/media-assets')->assertJsonPath('data.quota_gb', 50)->assertJsonPath('data.policy', 'public');
    $keys = $this->postJson("{$this->base}/{$id}/credentials")->assertOk()->json('data');
    expect($keys)->toMatchArray(['endpoint' => 'https://s3.sim.local', 'bucket' => 'media-assets'])->and($keys['access_key'])->toStartWith('SIM')->and(strlen($keys['secret_key']))->toBe(40);
    $this->getJson($this->base)->assertJsonMissingPath('data.0.secret_key');   // never in the list

    $this->putJson("{$this->base}/{$id}", ['quota_gb' => null, 'policy' => 'private', 'versioning' => true])->assertOk()
        ->assertJsonPath('data.quota_gb', null)->assertJsonPath('data.policy', 'private')->assertJsonPath('data.versioning', true);

    $bucket = Bucket::query()->findOrFail($id);
    app(SimulatedCloudStack::class)->simulateBucketSize((string) $bucket->provider_bucket_id, 2 * 1024 ** 3);
    $this->artisan('platform:buckets:sync', ['--sizes' => true])->assertSuccessful();
    $this->getJson("{$this->base}/{$id}")->assertJsonPath('data.size_bytes', 2 * 1024 ** 3);
    $this->deleteJson("{$this->base}/{$id}", ['confirm_name' => 'media-assets'])->assertConflict();   // still holds objects
    app(SimulatedCloudStack::class)->simulateBucketSize((string) $bucket->provider_bucket_id, 0);
    $this->deleteJson("{$this->base}/{$id}", ['confirm_name' => 'nope'])->assertUnprocessable();
    $this->deleteJson("{$this->base}/{$id}", ['confirm_name' => 'media-assets'])->assertOk()->assertJsonPath('data.status', 'deleted');
    // The name is free again.
    $this->postJson($this->base, ['name' => 'media-assets', 'region_id' => $this->region->id])->assertCreated();
});

it('keeps to the organization\'s bucket limit', function (): void {
    app(Quotas::class)->setOverride($this->org, 'storage.buckets', null, 1);
    $this->postJson($this->base, ['name' => 'ab', 'region_id' => $this->region->id])->assertUnprocessable()->assertJsonValidationErrors(['name']);   // 3 characters at least
    $this->postJson($this->base, ['name' => 'first', 'region_id' => $this->region->id])->assertCreated();
    $this->postJson($this->base, ['name' => 'second', 'region_id' => $this->region->id])->assertUnprocessable()->assertJsonValidationErrors(['name' => 'buckets']);
});
