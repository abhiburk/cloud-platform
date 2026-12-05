<?php

declare(strict_types=1);

use App\Filament\Resources\Catalog\Pages\ManageSizes;
use App\Filament\Support\CloudBillPrice;
use App\Models\Staff;
use App\Models\User;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Modules\Billing\Application\Prices;
use Modules\Billing\CloudBill\CloudBillClient;
use Modules\Billing\Domain\BillingProfile;
use Modules\Catalog\Application\CatalogSync;
use Modules\Catalog\Domain\Image;
use Modules\Catalog\Domain\PlanTier;
use Modules\Catalog\Domain\ProductOffering;
use Modules\Catalog\Domain\Region;
use Modules\Catalog\Domain\Size;
use Modules\Infrastructure\Application\Connections;
use Modules\Infrastructure\Contracts\InventoryKind;
use Modules\Infrastructure\Domain\Connection;
use Modules\Infrastructure\Simulated\SimulatedCatalog;
use Modules\Organizations\Domain\Member;

/* The catalog (slice 3a): synced from the simulated CloudStack, curated by staff, priced by a fake CloudBill. */

beforeEach(function (): void {
    config(['cloudbill.key' => 'cbk_test_key']);
    app()->forgetInstance(CloudBillClient::class);
    app(SimulatedCatalog::class)->seed();
    // CloudBill's rates per offering; a quote line is rate × quantity (the fake's arithmetic, not the platform's).
    $this->rates = ['cloud.compute.plan.starter' => '3.5', 'cloud.compute.plan.standard' => '7'];
    $this->quotes = [];
    Http::fake(function (Request $request) {
        $path = (string) parse_url($request->url(), PHP_URL_PATH);
        if (str_ends_with($path, '/pricing/quotes')) {
            $this->quotes[] = $request->data();
            foreach ($request['items'] as $item) {
                if (! isset($this->rates[$item['offering']])) {
                    return Http::response(['code' => 'validation_failed', 'title' => 'No price', 'errors' => [['field' => 'items', 'message' => 'No active price.']]], 422);
                }
            }

            return Http::response(['data' => ['currency' => 'INR', 'lines' => array_map(fn (array $item) => [
                'offering' => $item['offering'], 'total' => ['amount' => bcmul($this->rates[$item['offering']], $item['quantity'], 2), 'currency' => 'INR'],
            ], $request['items'])]]);
        }

        return match (true) {
            str_ends_with($path, '/pricing/price-books') => Http::response(['data' => [['code' => 'list', 'name' => 'List prices', 'is_default' => true, 'status' => 'active'],
                ['code' => 'enterprise', 'name' => 'Enterprise', 'is_default' => false, 'status' => 'active'], ['code' => 'old', 'name' => 'Old', 'is_default' => false, 'status' => 'archived']]]),
            // A customer's own book: prices the basic plan (not in the default book) and the small offering again.
            str_ends_with($path, '/pricing/price-books/enterprise/prices') => Http::response(['data' => [
                ['code' => 'basic-hour', 'offering' => 'cloud.compute.plan.basic', 'charge_type' => 'usage', 'meter' => 'compute.instance.hours', 'billing_cycles' => [], 'status' => 'active'],
                ['code' => 'small-month', 'offering' => 'compute.gp.small', 'charge_type' => 'recurring', 'meter' => null, 'billing_cycles' => ['monthly'], 'status' => 'active'],
            ]]),
            str_ends_with($path, '/pricing/price-books/old/prices') => Http::response(['data' => [
                ['code' => 'x', 'offering' => 'never.shown', 'charge_type' => 'usage', 'meter' => 'compute.instance.hours', 'billing_cycles' => [], 'status' => 'active'],
            ]]),
            str_ends_with($path, '/pricing/price-books/list/prices') => Http::response(['data' => [
                ['code' => 'small-hour', 'offering' => 'compute.gp.small', 'charge_type' => 'usage', 'meter' => 'compute.instance.hours', 'billing_cycles' => [], 'status' => 'active', 'rates' => [['currency' => 'INR', 'unit_amount' => '3.5']]],
                ['code' => 'ip-month', 'offering' => 'network.public_ip.v4', 'charge_type' => 'recurring', 'meter' => null, 'billing_cycles' => ['monthly'], 'status' => 'active', 'rates' => [['currency' => 'INR', 'billing_cycle' => 'monthly', 'unit_amount' => '300']]],
                ['code' => 'old', 'offering' => 'compute.gp.large', 'charge_type' => 'usage', 'meter' => 'compute.instance.hours', 'billing_cycles' => [], 'status' => 'archived', 'rates' => []],
            ]]),
            str_ends_with($path, '/pricing/commitment-definitions') => Http::response(['data' => []]),   // nothing paid monthly
            str_ends_with($path, '/catalog/meters/compute.instance.hours') => Http::response(['data' => ['code' => 'compute.instance.hours', 'unit' => 'hour']]),
            default => Http::response(['code' => 'not_found'], 404),
        };
    });
    $this->owner = User::factory()->create()->fresh();
    $this->org = $this->actingAs($this->owner)->postJson('/api/v1/organizations', ['name' => 'Globex'])->json('data.id');
    BillingProfile::query()->create(['organization_id' => $this->org, 'setup_idempotency_key' => (string) Str::uuid(), 'currency' => 'INR', 'payment_model' => 'prepaid',
        'cloudbill_customer_id' => 'cus_1', 'cloudbill_billing_account_id' => 'ba_1', 'ready_for_service' => true]);
});

/** Offered; CloudBill quotes its published offering when the fake has a rate for it. */
function offer(Size $size): void
{
    $size->forceFill(['is_enabled' => true])->save();
}

it('imports the cloud\'s places as hidden regions once, imports plans and images hidden (one image per name, its template in each region), keeps staff names, and marks what the cloud dropped', function (): void {
    // The simulator's four templates match seeded versions (Ubuntu 24.04 LTS…): mapped, no new images.
    expect(importCatalog())->toBe(['regions' => 2, 'regions_sync' => 0, 'images' => 0, 'sizes' => 10, 'network_offerings' => 2, 'missing' => 0])
        ->and(importCatalog())->toBe(['regions' => 0, 'regions_sync' => 0, 'images' => 0, 'sizes' => 0, 'network_offerings' => 0, 'missing' => 0])
        ->and(Region::query()->where('is_enabled', true)->count() + Image::query()->where('is_enabled', true)->count() + Size::query()->where('is_enabled', true)->count())->toBe(0);

    $starter = Size::query()->where('code', 'starter')->sole();
    $starter->update(['name' => 'Nano']);
    DB::table('sim_compute_offerings')->where('code', 'starter')->update(['cpu' => 2]);
    DB::table('sim_compute_offerings')->where('code', 'memory')->delete();
    // Plans are the tenant's (S3a): the sync leaves them alone; the plan's region row reports the change instead.
    expect(app(CatalogSync::class)->sync()['missing'])->toBe(0)
        ->and($starter->refresh()->name)->toBe('Nano')->and($starter->cpu)->toBe(1)
        ->and(Size::query()->where('code', 'memory')->sole()->offeringIn(Region::query()->value('id')))->not->toBeNull();
});

it('knows what CloudBill has priced, in any active price book, by billing option and book', function (): void {
    // Archived prices and archived books don't count; a customer's own book does (only its customers can buy from it).
    expect(app(Prices::class)->pricedOfferings())->toBe(['compute.gp.small' => ['Hourly', 'Monthly'], 'network.public_ip.v4' => ['Monthly'], 'cloud.compute.plan.basic' => ['Hourly']])
        ->and(app(Prices::class)->pricedBooks())->toBe(['compute.gp.small' => ['Default', 'Enterprise'], 'network.public_ip.v4' => ['Default'], 'cloud.compute.plan.basic' => ['Enterprise']]);

    // A plan priced only in Enterprise can be offered, and the admin says where it is priced.
    importCatalog();
    $basic = Size::query()->where('code', 'basic')->sole();
    expect(CloudBillPrice::priced($basic))->toBeTrue()->and(CloudBillPrice::summary($basic))->toBe('Hourly · only in Enterprise');
});

it('shows members only what staff enabled, with CloudBill\'s price for their account', function (): void {
    importCatalog();
    $mumbai = Region::query()->where('code', 'in-mum-1')->sole();
    $mumbai->update(['is_enabled' => true, 'location' => 'Mumbai, India']);
    Region::query()->where('code', 'in-pnq-1')->update(['is_enabled' => true]);
    Image::query()->where('name', 'Ubuntu 24.04 LTS')->update(['is_enabled' => true]);
    $debian = Image::query()->where('name', 'Debian 12')->sole();
    $debian->update(['is_enabled' => true]);
    ProductOffering::query()->where('product_id', $debian->id)->where('region_id', '!=', $mumbai->id)->delete();   // Debian: Mumbai only
    offer(Size::query()->where('code', 'starter')->sole());
    offer(Size::query()->where('code', 'standard')->sole());
    offer(Size::query()->where('code', 'memory')->sole());   // CloudBill has no price for it

    $member = User::factory()->create()->fresh();
    Member::query()->create(['organization_id' => $this->org, 'user_id' => $member->id, 'role' => 'member']);
    $catalog = $this->actingAs($member)->getJson("/api/v1/organizations/{$this->org}/catalog")->assertOk()->json('data');

    expect(collect($catalog['regions'])->pluck('code')->all())->toBe(['in-mum-1', 'in-pnq-1'])
        ->and(collect($catalog['images'])->firstWhere('name', 'Ubuntu 24.04 LTS')['regions'])->toHaveCount(2)
        ->and(collect($catalog['images'])->firstWhere('name', 'Debian 12')['regions'])->toHaveCount(1)
        ->and(collect($catalog['sizes'])->pluck('code')->all())->toBe(['starter', 'standard']);   // memory: unpriced, left out
    expect($catalog['sizes'][0]['price'])->toBe(['unit' => 'hour', 'amount' => ['amount' => '3.50', 'currency' => 'INR'], 'monthly' => ['amount' => '2555.00', 'currency' => 'INR'], 'excludes_tax' => true]);

    // The monthly figure is CloudBill's quote for 730 hours; quotes are cached per account.
    expect(collect($this->quotes[0]['items'])->pluck('quantity')->unique()->values()->all())->toBe(['1', '730'])
        ->and($this->quotes[0]['billing_account_id'])->toBe('ba_1');
    $count = count($this->quotes);
    $this->getJson("/api/v1/organizations/{$this->org}/catalog")->assertOk();
    expect(count($this->quotes))->toBe($count);

    // Hidden in a disabled region; nothing for outsiders.
    Region::query()->where('code', 'in-pnq-1')->update(['is_enabled' => false]);
    expect(collect($this->getJson("/api/v1/organizations/{$this->org}/catalog")->json('data.images'))->firstWhere('name', 'Ubuntu 24.04 LTS')['regions'])->toHaveCount(1);
    $this->actingAs(User::factory()->create()->fresh())->getJson("/api/v1/organizations/{$this->org}/catalog")->assertNotFound();
});

it('shows a plan\'s prices from CloudBill and lets staff offer it only once it has one', function (): void {
    importCatalog();
    $this->actingAs(Staff::query()->create(['name' => 'Ops', 'email' => 'ops@jeev.cloud', 'password' => 'a long staff password', 'is_active' => true]), 'staff');
    $size = Size::query()->where('code', 'basic')->sole();
    pricedInCloudBill([]);

    // Not priced in CloudBill: "Offered" stays off, whatever the form sends.
    $this->get('/admin/catalog/sizes')->assertOk()->assertSee('Not priced');
    Livewire::test(ManageSizes::class)->callTableAction('edit', $size, data: ['name' => 'Basic', 'is_enabled' => true])->assertHasNoTableActionErrors();
    expect($size->refresh()->name)->toBe('Basic')->and($size->is_enabled)->toBeFalse();

    pricedInCloudBill(['cloud.compute.plan.basic' => ['Hourly', 'Monthly']]);
    $this->get('/admin/catalog/sizes')->assertOk()->assertSee('Hourly · Monthly')->assertSee('offering-prices');
    Livewire::test(ManageSizes::class)->callTableAction('edit', $size, data: ['name' => 'Basic', 'is_enabled' => true])->assertHasNoTableActionErrors();
    expect($size->refresh()->is_enabled)->toBeTrue();

    $this->get('/admin/catalog/regions')->assertOk();
    $this->get('/admin/catalog/images')->assertOk();
});

it('makes products from a cloud offering: specs filled and locked, available in every region of the connection', function (): void {
    importCatalog();
    $this->actingAs(Staff::query()->create(['name' => 'Ops', 'email' => 'ops@jeev.cloud', 'password' => 'a long staff password', 'is_active' => true]), 'staff');
    $connection = Connection::query()->where('code', 'sim')->sole();
    $regions = Region::query()->where('connection_id', $connection->id)->count();
    $offering = collect(app(Connections::class)->inventory($connection, InventoryKind::ComputeOfferings))->first(fn ($i) => is_numeric($i->details['CPU'] ?? null));

    Livewire::test(ManageSizes::class)->mountAction('create')
        ->fillForm(['cloud_connection_id' => $connection->id])->fillForm(['cloud_offering_id' => $offering->id])
        ->fillForm(['tier_id' => PlanTier::query()->value('id'), 'code' => 'from-cloud'])->callMountedAction()->assertHasNoActionErrors();
    $size = Size::query()->where('code', 'from-cloud')->sole();
    expect($size->cpu)->toBe((int) $offering->details['CPU'])->and($size->name)->toBe($offering->name)   // filled from the offering, never typed
        ->and(ProductOffering::query()->where('product_type', ProductOffering::PLAN)->where('product_id', $size->id)->pluck('offering_id')->unique()->all())->toBe([$offering->id])
        ->and(ProductOffering::query()->where('product_type', ProductOffering::PLAN)->where('product_id', $size->id)->count())->toBe($regions);

    $this->get('/admin/catalog/volume-plans')->assertOk();   // its list loads (it once failed on a misnamed query argument)
});

it('marks a region missing when its cloud no longer has its place, and never creates regions by itself', function (): void {
    importCatalog();
    $pune = Region::query()->where('code', 'in-pnq-1')->sole();
    DB::table('sim_networks')->where('zone_id', $pune->provider_zone_id)->delete();   // its shared network goes with it
    DB::table('sim_zones')->where('id', $pune->provider_zone_id)->delete();
    expect(app(CatalogSync::class)->sync()['missing'])->toBeGreaterThanOrEqual(1)
        ->and($pune->refresh()->missing_at)->not->toBeNull()->and($pune->is_enabled)->toBeFalse();
    DB::table('catalog_images')->delete();
    Region::query()->delete();
    app(CatalogSync::class)->sync();
    expect(Region::query()->count())->toBe(0);
});

it('lets staff make a custom plan with limits, on custom offerings only', function (): void {
    importCatalog();
    $this->actingAs(Staff::query()->create(['name' => 'Ops', 'email' => 'ops@jeev.cloud', 'password' => 'a long staff password', 'is_active' => true]), 'staff');
    Livewire::test(ManageSizes::class)->callAction('create', data: ['tier_id' => PlanTier::query()->value('id'), 'name' => 'Custom', 'code' => 'custom', 'is_custom' => true,
        'min_cpu' => 2, 'max_cpu' => 16, 'min_memory_gb' => 1, 'max_memory_gb' => 64, 'min_memory_per_cpu_gb' => 2, 'max_memory_per_cpu_gb' => 8, 'sort' => 9])->assertHasNoActionErrors();
    $plan = Size::query()->where('code', 'custom')->sole();
    // Its own vCPU and memory: its smallest machine (2 vCPU × 2 GB per vCPU).
    expect($plan->is_custom)->toBeTrue()->and($plan->cpu)->toBe(2)->and($plan->memory_mb)->toBe(4096)->and($plan->disk_gb)->toBe(0)->and($plan->is_enabled)->toBeFalse();
    // Limits that don't make sense are refused.
    Livewire::test(ManageSizes::class)->callAction('create', data: ['tier_id' => PlanTier::query()->value('id'), 'name' => 'Bad', 'code' => 'bad', 'is_custom' => true,
        'min_cpu' => 8, 'max_cpu' => 4, 'min_memory_gb' => 1, 'max_memory_gb' => 64, 'min_memory_per_cpu_gb' => 1, 'max_memory_per_cpu_gb' => 8])->assertHasActionErrors(['max_cpu']);
    $this->get('/admin/catalog/sizes')->assertOk()->assertSee('2–16');
});
