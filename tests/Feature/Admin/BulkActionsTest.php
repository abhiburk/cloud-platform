<?php

declare(strict_types=1);

use App\Filament\Resources\Catalog\Pages\ManageImages;
use App\Filament\Resources\Catalog\Pages\ManageSizes;
use App\Models\Staff;
use Livewire\Livewire;
use Modules\Catalog\Domain\Image;
use Modules\Catalog\Domain\ProductOffering;
use Modules\Catalog\Domain\Region;
use Modules\Catalog\Domain\Size;
use Modules\Infrastructure\Simulated\SimulatedCatalog;

/* Bulk actions on product lists (docs/ADMIN_PLAN.md §7.5). */

beforeEach(function (): void {
    $this->actingAs(Staff::query()->create(['name' => 'Ops', 'email' => 'ops-bulk@jeev.cloud', 'password' => 'a long staff password', 'is_active' => true]), 'staff');
    app(SimulatedCatalog::class)->seed();
    importCatalog();
});

it('offers only sellable products, hides many, and matches many in a region', function (): void {
    $starter = Size::query()->where('code', 'starter')->sole();
    $starter->update(['cloudbill_offering' => 'compute.vm.starter', 'cloudbill_charge_type' => 'usage', 'cloudbill_meter' => 'compute.instance.hours', 'price_unit' => 'hour']);
    $basic = Size::query()->where('code', 'basic')->sole();   // no price
    Livewire::test(ManageSizes::class)->callTableBulkAction('offer', [$starter, $basic])->assertNotified();
    expect($starter->refresh()->is_enabled)->toBeTrue()->and($basic->refresh()->is_enabled)->toBeFalse();
    Livewire::test(ManageSizes::class)->callTableBulkAction('hide', [$starter]);
    expect($starter->refresh()->is_enabled)->toBeFalse();

    // OS versions: seeded ones without a template get the zone's template of the same name; others are listed.
    $region = Region::query()->where('code', 'in-mum-1')->sole();
    $ubuntu = Image::query()->where('name', 'Ubuntu 24.04 LTS')->sole();
    $alma = Image::query()->where('name', 'AlmaLinux 9')->sole();
    ProductOffering::query()->where('product_id', $ubuntu->id)->where('region_id', $region->id)->delete();
    Livewire::test(ManageImages::class)->callTableBulkAction('mapToRegion', [$ubuntu, $alma], data: ['region_id' => $region->id])->assertNotified();
    expect($ubuntu->offeringIn($region->id))->not->toBeNull()->and($alma->offeringIn($region->id))->toBeNull();
});
