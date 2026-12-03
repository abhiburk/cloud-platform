<?php

declare(strict_types=1);

use App\Filament\Resources\Catalog\Pages\ManageExtras;
use App\Filament\Resources\Catalog\Pages\ManageStorageClasses;
use App\Filament\Resources\Catalog\Pages\ViewStorageClass;
use App\Filament\Support\ProductAvailability;
use App\Models\Staff;
use Livewire\Livewire;
use Modules\Catalog\Domain\Extra;
use Modules\Catalog\Domain\ProductOffering;
use Modules\Catalog\Domain\Region;
use Modules\Infrastructure\Simulated\SimulatedCatalog;

/* Storage classes (docs/ADMIN_PLAN.md S3b): SSD, HDD… each mapped per region to a custom-size disk offering. */

beforeEach(function (): void {
    $this->actingAs(Staff::query()->create(['name' => 'Ops', 'email' => 'ops-storage@jeev.cloud', 'password' => 'a long staff password', 'is_active' => true]), 'staff');
    app(SimulatedCatalog::class)->seed();
    importCatalog();
});

it('lists storage classes on their own page, not with options and licences', function (): void {
    Livewire::test(ManageStorageClasses::class)->assertSee('SSD block storage')->assertSee('2 regions');
    Livewire::test(ManageExtras::class)->assertDontSee('SSD block storage');

    Livewire::test(ManageStorageClasses::class)->callAction('create', data: ['name' => 'HDD', 'code' => 'block_storage_hdd', 'sort' => 5])->assertHasNoActionErrors();
    expect(Extra::query()->where('code', 'block_storage_hdd')->sole())->kind->toBe(Extra::VOLUME)->quantity_basis->toBe('gb')->is_enabled->toBeFalse();
});

it('suggests the disk offering whose name or tags mention the class, and shows each region\'s status', function (): void {
    $hdd = Extra::query()->create(['code' => 'block_storage_hdd', 'kind' => Extra::VOLUME, 'name' => 'HDD', 'quantity_basis' => 'gb']);
    expect(ProductAvailability::storageClass($hdd)->suggest())->toBe(Region::query()->count())
        ->and(ProductOffering::query()->where('product_id', $hdd->id)->pluck('offering_id')->unique()->all())->toBe(['do-hdd']);
    Livewire::test(ViewStorageClass::class, ['record' => $hdd->id])->assertOk()->assertSee('Availability by region')->assertSee('HDD (custom size)')->assertSee('Ready');

    ProductOffering::query()->where('product_id', $hdd->id)->update(['offering_id' => 'gone']);
    Livewire::test(ViewStorageClass::class, ['record' => $hdd->id])->assertSee('Offering missing in the cloud');
});
