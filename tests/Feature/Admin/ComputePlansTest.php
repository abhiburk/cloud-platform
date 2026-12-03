<?php

declare(strict_types=1);

use App\Filament\Resources\Catalog\Pages\ManagePlanCategories;
use App\Filament\Resources\Catalog\Pages\ManageSizes;
use App\Filament\Resources\Catalog\Pages\ViewSize;
use App\Filament\Support\ProductAvailability;
use App\Models\Staff;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Modules\Catalog\Domain\PlanCategory;
use Modules\Catalog\Domain\PlanTier;
use Modules\Catalog\Domain\ProductOffering;
use Modules\Catalog\Domain\Region;
use Modules\Catalog\Domain\Size;
use Modules\Infrastructure\Application\Connections;
use Modules\Infrastructure\Simulated\SimulatedCatalog;

/* Compute plans (docs/ADMIN_PLAN.md S3a): category › tier › plan, each mapped per region to a compute offering. */

beforeEach(function (): void {
    $this->actingAs(Staff::query()->create(['name' => 'Ops', 'email' => 'ops-plans@jeev.cloud', 'password' => 'a long staff password', 'is_active' => true]), 'staff');
    app(SimulatedCatalog::class)->seed();
    importCatalog();
});

it('groups plans in categories and tiers', function (): void {
    Livewire::test(ManagePlanCategories::class)->assertSee('General purpose')->assertSee('Regular')
        ->callAction('create', data: ['name' => 'CPU-optimised', 'sort' => 2, 'tiers' => [['name' => 'Premium AMD', 'description' => null]]])->assertHasNoActionErrors();
    $tier = PlanTier::query()->where('name', 'Premium AMD')->sole();
    expect($tier->category->name)->toBe('CPU-optimised');

    Livewire::test(ManageSizes::class)->callAction('create', data: ['tier_id' => $tier->id, 'name' => 'C 8', 'code' => 'c-8', 'cpu' => 8, 'memory_mb' => 16384, 'disk_gb' => 0, 'sort' => 1])
        ->assertHasNoActionErrors();
    expect(Size::query()->where('code', 'c-8')->sole())->tier_id->toBe($tier->id)->is_enabled->toBeFalse();
});

it('shows each region\'s compute offering and status, and suggests, changes and removes it', function (): void {
    $plan = Size::query()->where('code', 'starter')->sole();
    $region = Region::query()->orderBy('code')->first();
    Livewire::test(ViewSize::class, ['record' => $plan->id])->assertOk()->assertSee('Availability by region')->assertSee('Ready');

    // The cloud's offering changes: the row says so; the plan stays as staff set it.
    DB::table('sim_compute_offerings')->where('code', 'starter')->update(['cpu' => 2]);
    app(Connections::class)->forget($region->connection);
    Livewire::test(ViewSize::class, ['record' => $plan->id])->assertSee('Specs differ');

    ProductOffering::query()->where('product_id', $plan->id)->delete();
    Livewire::test(ViewSize::class, ['record' => $plan->id])->assertSee('Not available here');

    // A 1 vCPU plan matches no offering now (the starter one has 2): nothing suggested; a 2 vCPU plan matches.
    expect(ProductAvailability::plan($plan)->suggest())->toBe(0);
    $two = Size::query()->create(['tier_id' => $plan->tier_id, 'code' => 'two', 'name' => 'Two', 'cpu' => 2, 'memory_mb' => $plan->memory_mb, 'disk_gb' => $plan->disk_gb]);
    expect(ProductAvailability::plan($two)->suggest())->toBe(Region::query()->count())
        ->and($two->offeringIn($region->id)?->offering_id)->toBe(DB::table('sim_compute_offerings')->where('code', 'starter')->value('id'));
});

it('imports a connection\'s compute offerings as hidden plans once', function (): void {
    expect(Size::query()->count())->toBe(10)->and(Size::query()->where('is_enabled', true)->count())->toBe(0)
        ->and(ProductOffering::query()->where('product_type', ProductOffering::PLAN)->count())->toBe(10 * Region::query()->count());
    $connection = Region::query()->first()->connection;
    Livewire::test(ManageSizes::class)->callAction('importPlans', data: ['connection_id' => $connection->id, 'tier_id' => PlanTier::query()->value('id')])->assertHasNoActionErrors();
    expect(Size::query()->count())->toBe(10);
    expect(PlanCategory::query()->count())->toBe(1);
});
