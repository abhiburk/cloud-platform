<?php

declare(strict_types=1);

use App\Filament\Resources\Catalog\Pages\ViewRegion;
use App\Filament\Support\RegionProducts;
use App\Filament\Widgets\ReadyToSell;
use App\Filament\Widgets\RelatedRecordsTable;
use App\Models\Staff;
use Livewire\Livewire;
use Modules\Catalog\Application\SalesReadiness;
use Modules\Catalog\Domain\Image;
use Modules\Catalog\Domain\ProductOffering;
use Modules\Catalog\Domain\Region;
use Modules\Catalog\Domain\Size;
use Modules\Infrastructure\Domain\Connection;
use Modules\Infrastructure\Simulated\SimulatedCatalog;

/* Ready to sell (docs/ADMIN_PLAN.md §7): what keeps products from customers, counted, with where to fix it. */

beforeEach(function (): void {
    $this->actingAs(Staff::query()->create(['name' => 'Ops', 'email' => 'ops-ready@jeev.cloud', 'password' => 'a long staff password', 'is_active' => true]), 'staff');
    app(SimulatedCatalog::class)->seed();
    importCatalog();
});

function readiness(): array
{
    return collect(app(SalesReadiness::class)->issues())->mapWithKeys(fn (array $i) => [$i['key'] => $i['count']])->all();
}

it('counts products offered in no region, without a price, gone from the cloud, or ready but hidden', function (): void {
    $starter = Size::query()->where('code', 'starter')->sole();
    $starter->update(['cloudbill_offering' => 'compute.vm.starter', 'cloudbill_charge_type' => 'usage', 'cloudbill_meter' => 'compute.instance.hours', 'price_unit' => 'hour']);
    expect(readiness())->toMatchArray(['plan.no_price' => 9, 'plan.hidden_ready' => 1]);   // the 10 imported plans: one priced

    $starter->update(['is_enabled' => true]);
    ProductOffering::query()->where('product_id', $starter->id)->update(['offering_id' => 'gone']);
    expect(readiness())->toMatchArray(['plan.gone' => Region::query()->count()]);
    ProductOffering::query()->where('product_id', $starter->id)->delete();
    expect(readiness())->toMatchArray(['plan.no_region' => 1]);

    // An offered region with no offered plan or OS version available in it.
    Region::query()->first()->update(['is_enabled' => true]);
    expect(readiness())->toMatchArray(['regions.empty' => 1]);
    Image::query()->where('name', 'Ubuntu 24.04 LTS')->update(['is_enabled' => true]);
    Connection::query()->update(['status' => 'failed']);
    expect(readiness())->toMatchArray(['connections.down' => 1]);

    Livewire::test(ReadyToSell::class)->assertSee('Ready to sell')->assertSee('Compute plans: no CloudBill price')->assertSee('Connections not connected');
});

it('shows on a region page what is sold there, and which kinds it lacks', function (): void {
    $region = Region::query()->where('code', 'in-mum-1')->sole();
    Image::query()->where('name', 'Ubuntu 24.04 LTS')->update(['is_enabled' => true]);
    expect(RegionProducts::gaps($region->id))->toBe(['Compute plans', 'Storage classes', 'Network types']);

    Livewire::test(RelatedRecordsTable::class, ['scope' => 'region.products', 'ownerId' => $region->id])
        ->assertSee('Compute plans')->assertSee('OS versions')->assertSee('Ubuntu 24.04 LTS')->assertSee('Sold')->assertSee('Hidden');
    Livewire::test(ViewRegion::class, ['record' => $region->id])->assertOk()
        ->assertSee('Sold in this region')->assertSee('No compute plans sold');
});
