<?php

declare(strict_types=1);

use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Modules\Billing\CloudBill\CloudBillClient;
use Modules\Catalog\Application\CatalogPublisher;
use Modules\Catalog\Domain\Extra;
use Modules\Catalog\Domain\NetworkOffering;
use Modules\Catalog\Domain\PlanTier;
use Modules\Catalog\Domain\Size;

/* CloudBill ADR-0064: the platform publishes its services and offerings; CloudBill prices them. */

beforeEach(function (): void {
    // A CloudBill that keeps what it is sent (services, meters, offerings and their versions).
    $this->cb = ['services' => ['cloud.compute' => true], 'meters' => ['compute.instance.hours' => true], 'offerings' => []];
    $this->down = false;
    $this->calls = [];
    Http::fake(['cb.test/*' => function (Request $r) {
        $path = (string) str((string) parse_url($r->url(), PHP_URL_PATH))->after('/api/v1/');
        $this->calls[] = $r->method().' '.$path;
        if ($this->down) {
            return Http::response(['code' => 'unavailable'], 503);
        }
        if ($r->method() === 'GET' && preg_match('#^catalog/(services|meters|offerings)/([^/]+)$#', $path, $m)) {
            $kind = $m[1];
            $found = $this->cb[$kind][$m[2]] ?? null;

            if ($found === null) {
                return Http::response(['code' => 'not_found'], 404);
            }

            // Like CloudBill: an offering's name is its current version's.
            return Http::response(['data' => $kind === 'offerings' && is_array($found)
                ? [...array_diff_key($found, ['name' => 1]), 'current_version' => ['version_number' => $found['version'] ?? 1, 'name' => $found['name']]]
                : (is_array($found) ? $found : ['code' => $m[2]])]);
        }
        if ($r->method() === 'POST' && preg_match('#^catalog/(services|meters|offerings)$#', $path, $m)) {
            $this->cb[$m[1]][$r['code']] = $r->data();

            return Http::response(['data' => $r->data()], 201);
        }
        if ($r->method() === 'PATCH' && preg_match('#^catalog/offerings/([^/]+)$#', $path, $m)) {
            $this->cb['offerings'][$m[1]] = [...$this->cb['offerings'][$m[1]], ...$r->data()];

            return Http::response(['data' => $this->cb['offerings'][$m[1]]]);
        }
        if ($r->method() === 'POST' && preg_match('#^catalog/offerings/([^/]+)/versions$#', $path, $m)) {
            $this->cb['offerings'][$m[1]]['name'] = $r['name'];
            $this->cb['offerings'][$m[1]]['version'] = ($this->cb['offerings'][$m[1]]['version'] ?? 1) + 1;

            return Http::response(['data' => ['version_number' => $this->cb['offerings'][$m[1]]['version']]], 201);
        }

        return Http::response(['data' => []]);   // publishing a version
    }]);
    app()->instance(CloudBillClient::class, new CloudBillClient(app(HttpFactory::class), 'https://cb.test', 'test-key', 5, 1));
});

it('publishes every product as one offering under its service, with the unit and meter it is measured in, and nothing about prices', function (): void {
    $tier = PlanTier::query()->firstOrFail();
    $size = Size::query()->create(['tier_id' => $tier->id, 'code' => 'c2-4', 'name' => 'Compute c2-4', 'cpu' => 2, 'memory_mb' => 4096, 'disk_gb' => 0, 'sort' => 1, 'is_enabled' => false]);
    Extra::query()->create(['code' => 'block_ssd', 'kind' => Extra::VOLUME, 'name' => 'SSD', 'quantity_basis' => 'gb', 'is_enabled' => false]);
    Extra::query()->create(['code' => 'licence_windows', 'kind' => 'licence', 'name' => 'Windows Server', 'quantity_basis' => 'vcpu', 'is_enabled' => false]);
    NetworkOffering::query()->create(['kind' => NetworkOffering::ISOLATED, 'code' => 'standard', 'name' => 'Standard network', 'services' => [], 'egress_default_allow' => true, 'is_enabled' => false]);

    $r = app(CatalogPublisher::class)->publishAll();
    expect($r['failed'])->toBe(0)->and($r['published'])->toBeGreaterThanOrEqual(4)
        ->and($this->cb['services'])->toHaveKeys(['cloud.compute', 'cloud.storage', 'cloud.networking', 'cloud.licences', 'cloud.addons'])
        ->and($this->cb['meters'])->toHaveKeys(['storage.volume.hours', 'storage.image.hours', 'network.bandwidth.gb'])
        ->and($this->cb['meters']['storage.image.hours'])->toMatchArray(['aggregation' => 'duration', 'resource_type' => 'storage.image', 'time_unit' => 'hour'])
        ->and($this->cb['offerings']['cloud.compute.plan.c2-4'])->toMatchArray(['service' => 'cloud.compute', 'name' => 'Compute c2-4', 'unit_label' => 'machine', 'meter' => 'compute.instance.hours', 'publish' => true])
        ->and($this->cb['offerings']['cloud.storage.class.block_ssd'])->toMatchArray(['service' => 'cloud.storage', 'unit_label' => 'GB', 'meter' => 'storage.volume.hours'])
        ->and($this->cb['offerings']['cloud.licence.windows'])->toMatchArray(['service' => 'cloud.licences', 'unit_label' => 'vCPU'])
        ->and($this->cb['offerings']['cloud.network.type.standard'])->toMatchArray(['service' => 'cloud.networking', 'meter' => 'network.network.hours'])
        ->and(json_encode($this->cb['offerings']))->not->toContain('price')->not->toContain('billing_cycle');
    expect(DB::table('catalog_publications')->where('offering_code', 'cloud.compute.plan.c2-4')->value('published_at'))->not->toBeNull();

    // Unchanged: nothing sent again; sent again anyway (Publish to CloudBill): no new version, the name is the same.
    $this->calls = [];
    expect(app(CatalogPublisher::class)->publishAll())->toMatchArray(['published' => 0, 'failed' => 0]);
    expect(collect($this->calls)->filter(fn (string $c) => ! str_starts_with($c, 'GET'))->all())->toBe([]);
    expect(app(CatalogPublisher::class)->publishAll(force: true)['failed'])->toBe(0)
        ->and(collect($this->calls)->filter(fn (string $c) => str_contains($c, '/versions'))->all())->toBe([]);   // Renamed: a version with the new name.
    $size->forceFill(['name' => 'Compute 2 vCPU 4 GB'])->save();
    app(CatalogPublisher::class)->publishAll();
    expect($this->cb['offerings']['cloud.compute.plan.c2-4']['name'])->toBe('Compute 2 vCPU 4 GB')
        ->and($this->calls)->toContain('POST catalog/offerings/cloud.compute.plan.c2-4/versions', 'POST catalog/offerings/cloud.compute.plan.c2-4/versions/2/publish');

    // A product removed: its offering stays in CloudBill, inactive.
    NetworkOffering::query()->where('code', 'standard')->delete();
    expect(app(CatalogPublisher::class)->publishAll()['retired'])->toBe(1)
        ->and($this->cb['offerings']['cloud.network.type.standard']['status'])->toBe('inactive');
});

it('records a failure and publishes it on the next run', function (): void {
    Size::query()->create(['tier_id' => PlanTier::query()->firstOrFail()->id, 'code' => 'c1-2', 'name' => 'Compute c1-2', 'cpu' => 1, 'memory_mb' => 2048, 'disk_gb' => 0, 'sort' => 1, 'is_enabled' => false]);
    $this->down = true;
    expect(app(CatalogPublisher::class)->publishAll()['failed'])->toBeGreaterThan(0);
    $this->down = false;
    expect(app(CatalogPublisher::class)->publishAll()['failed'])->toBe(0)
        ->and($this->cb['offerings'])->toHaveKey('cloud.compute.plan.c1-2');
    $this->artisan('platform:catalog:publish')->assertSuccessful();
});

it('publishes a custom compute plan as two offerings, priced only when both are (docs/CUSTOM_COMPUTE.md)', function (): void {
    $plan = Size::query()->create(['tier_id' => PlanTier::query()->firstOrFail()->id, 'code' => 'custom', 'name' => 'Custom', 'cpu' => 1, 'memory_mb' => 1024, 'disk_gb' => 0, 'sort' => 9,
        'is_enabled' => false, 'is_custom' => true, 'min_cpu' => 1, 'max_cpu' => 16, 'min_memory_gb' => 1, 'max_memory_gb' => 64, 'min_memory_per_cpu_gb' => 1, 'max_memory_per_cpu_gb' => 8]);

    expect(app(CatalogPublisher::class)->publishAll()['failed'])->toBe(0)
        ->and($this->cb['offerings']['cloud.compute.plan.custom.vcpu'])->toMatchArray(['service' => 'cloud.compute', 'name' => 'Custom, per vCPU', 'unit_label' => 'vCPU', 'meter' => 'compute.instance.hours'])
        ->and($this->cb['offerings']['cloud.compute.plan.custom.memory'])->toMatchArray(['service' => 'cloud.compute', 'name' => 'Custom, per GB of memory', 'unit_label' => 'GB memory', 'meter' => 'compute.memory.hours'])
        ->and($this->cb['offerings'])->not->toHaveKey('cloud.compute.plan.custom')
        ->and($this->cb['meters']['compute.memory.hours'])->toMatchArray(['aggregation' => 'duration', 'resource_type' => 'compute.memory']);

    // Offered only once both parts have a price, on the options both have.
    pricedInCloudBill(['cloud.compute.plan.custom.vcpu' => ['Hourly', 'Monthly', 'Yearly']]);
    expect($plan->pricedOptions())->toBe([])->and($plan->sellable())->toBeFalse();
    pricedInCloudBill(['cloud.compute.plan.custom.vcpu' => ['Hourly', 'Monthly', 'Yearly'], 'cloud.compute.plan.custom.memory' => ['Hourly', 'Monthly']]);
    expect($plan->pricedOptions())->toBe(['Hourly', 'Monthly']);

    // A customer's choice within the limits, and the memory per vCPU.
    expect($plan->customProblem(4, 8))->toBeNull()
        ->and($plan->customProblem(17, 32))->toContain('1 to 16 vCPU')
        ->and($plan->customProblem(2, 128))->toContain('1 to 64 GB')
        ->and($plan->customProblem(8, 4))->toContain('per vCPU')->and($plan->customProblem(1, 9))->toContain('per vCPU');
});
