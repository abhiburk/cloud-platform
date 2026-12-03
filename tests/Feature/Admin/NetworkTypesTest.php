<?php

declare(strict_types=1);

use App\Filament\Resources\Catalog\Pages\ManageNetworkOfferings;
use App\Filament\Resources\Catalog\Pages\ViewNetworkOffering;
use App\Filament\Support\ProductAvailability;
use App\Models\Staff;
use Livewire\Livewire;
use Modules\Catalog\Domain\NetworkOffering;
use Modules\Catalog\Domain\ProductOffering;
use Modules\Catalog\Domain\Region;
use Modules\Infrastructure\Simulated\SimulatedCatalog;

/* Network types (docs/ADMIN_PLAN.md S3e): the tenant's, each mapped per region to an isolated network offering. */

beforeEach(function (): void {
    $this->actingAs(Staff::query()->create(['name' => 'Ops', 'email' => 'ops-net@jeev.cloud', 'password' => 'a long staff password', 'is_active' => true]), 'staff');
    app(SimulatedCatalog::class)->seed();
    importCatalog();
});

it('imports the connection\'s isolated network offerings as hidden types once, mapped in its regions', function (): void {
    expect(NetworkOffering::query()->count())->toBe(2)->and(NetworkOffering::query()->where('is_enabled', true)->count())->toBe(0)
        ->and(ProductOffering::query()->where('product_type', ProductOffering::NETWORK_TYPE)->count())->toBe(2 * Region::query()->count());
    Livewire::test(ManageNetworkOfferings::class)->assertSee('2 regions')
        ->callAction('importNetworkTypes', data: ['connection_id' => Region::query()->first()->connection_id])->assertHasNoActionErrors();
    expect(NetworkOffering::query()->count())->toBe(2);

    Livewire::test(ManageNetworkOfferings::class)->callAction('create', data: ['name' => 'High bandwidth', 'code' => 'high-bw', 'egress_default_allow' => true, 'sort' => 3])->assertHasNoActionErrors();
    expect(NetworkOffering::query()->where('code', 'high-bw')->sole())->services->toBe([])->is_enabled->toBeFalse();
});

it('shows each region\'s network offering, and suggests the one of the same name', function (): void {
    $type = NetworkOffering::query()->where('code', 'isolated-standard')->sole();
    Livewire::test(ViewNetworkOffering::class, ['record' => $type->id])->assertOk()->assertSee('Availability by region')->assertSee('Ready');
    ProductOffering::query()->where('product_id', $type->id)->delete();
    Livewire::test(ViewNetworkOffering::class, ['record' => $type->id])->assertSee('Not available here');
    expect(ProductAvailability::networkType($type)->suggest())->toBe(Region::query()->count());
});
