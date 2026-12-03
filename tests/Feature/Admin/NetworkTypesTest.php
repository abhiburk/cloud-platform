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

it('imports VPC offerings as VPC types mapped to the zone\'s VPC offering, kept apart from private networks', function (): void {
    $connection = Region::query()->first()->connection;
    $connection->update(['services' => [...$connection->services, 'vpc']]);
    Livewire::test(ManageNetworkOfferings::class)->callAction('importNetworkTypes', data: ['connection_id' => $connection->id])->assertHasNoActionErrors();
    $vpc = NetworkOffering::query()->where('kind', NetworkOffering::VPC)->sole();
    expect($vpc->name)->toBe('Default VPC offering')
        ->and(ProductOffering::query()->where('product_id', $vpc->id)->pluck('offering_id')->unique()->all())->toBe(['vpc-default']);
    Livewire::test(ViewNetworkOffering::class, ['record' => $vpc->id])->assertSee('VPC offering')->assertSee('Ready');
    Livewire::test(ManageNetworkOfferings::class)->filterTable('kind', 'vpc')->assertCanSeeTableRecords([$vpc])
        ->assertCanNotSeeTableRecords(NetworkOffering::query()->where('kind', NetworkOffering::ISOLATED)->get());
});

it('imports L2 offerings and the zones\' shared networks as types, a shared one only in its zone\'s region', function (): void {
    $connection = Region::query()->first()->connection;
    $connection->update(['services' => [...$connection->services, 'l2_networks', 'shared_networks']]);
    Livewire::test(ManageNetworkOfferings::class)->callAction('importNetworkTypes', data: ['connection_id' => $connection->id])->assertHasNoActionErrors();
    expect(NetworkOffering::query()->where('kind', NetworkOffering::L2)->sole()->name)->toBe('L2 network');
    $shared = NetworkOffering::query()->where('kind', NetworkOffering::SHARED)->get();
    expect($shared)->toHaveCount(Region::query()->count());   // one shared network per zone, each mapped in its own region only
    foreach ($shared as $type) {
        expect(ProductOffering::query()->where('product_id', $type->id)->count())->toBe(1);
    }
    // Free to offer without a price.
    $shared->first()->update(['is_enabled' => true]);
    expect($shared->first()->refresh()->is_enabled)->toBeTrue();
});
