<?php

declare(strict_types=1);

use App\Filament\Resources\Catalog\Pages\ManageImages;
use App\Filament\Resources\Catalog\Pages\ViewImage;
use App\Filament\Support\ProductAvailability;
use App\Models\Staff;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Modules\Catalog\Domain\Image;
use Modules\Catalog\Domain\OperatingSystem;
use Modules\Catalog\Domain\ProductOffering;
use Modules\Catalog\Domain\Region;
use Modules\Infrastructure\Simulated\SimulatedCatalog;

/* Images (docs/ADMIN_PLAN.md S3c): one per OS version, mapped per region to that zone's template. */

beforeEach(function (): void {
    $this->actingAs(Staff::query()->create(['name' => 'Ops', 'email' => 'ops-images@jeev.cloud', 'password' => 'a long staff password', 'is_active' => true]), 'staff');
    app(SimulatedCatalog::class)->seed();
    importCatalog();
});

it('maps templates to the seeded versions of the same name, and adds the others under their OS, once', function (): void {
    expect(OperatingSystem::query()->where('name', 'Ubuntu')->sole()->iconUrl())->toEndWith('/images/os/ubuntu.svg');
    $ubuntu = Image::query()->where('name', 'Ubuntu 24.04 LTS')->sole();
    expect($ubuntu)->os_name->toBe('Ubuntu')->os_version->toBe('24.04 LTS')->is_enabled->toBeFalse()
        ->and(ProductOffering::query()->where('product_type', ProductOffering::IMAGE)->where('product_id', $ubuntu->id)->count())->toBe(Region::query()->count());

    $connection = Region::query()->first()->connection;
    Livewire::test(ManageImages::class)->assertSee('Linux › Ubuntu')->callAction('importImages', data: ['connection_id' => $connection->id])->assertHasNoActionErrors();
    $count = Image::query()->count();
    DB::table('sim_templates')->insert(['id' => (string) Str::uuid7(), 'name' => 'AlmaLinux 9.6', 'os_family' => 'linux', 'min_disk_gb' => 10, 'zone_id' => Region::query()->first()->provider_zone_id, 'created_at' => now(), 'updated_at' => now()]);
    Livewire::test(ManageImages::class)->callAction('importImages', data: ['connection_id' => $connection->id])->assertHasNoActionErrors();
    $alma = Image::query()->where('name', 'AlmaLinux 9.6')->sole();
    expect(Image::query()->count())->toBe($count + 1)->and($alma->operatingSystem->name)->toBe('AlmaLinux')->and($alma->os_version)->toBe('9.6')->and($alma->iconUrl())->toEndWith('/images/os/almalinux.svg');
});

it('shows each region\'s template, and suggests the zone\'s template of the same name', function (): void {
    $ubuntu = Image::query()->where('name', 'Ubuntu 24.04 LTS')->sole();
    Livewire::test(ViewImage::class, ['record' => $ubuntu->id])->assertOk()->assertSee('Availability by region')->assertSee('Ready');

    ProductOffering::query()->where('product_id', $ubuntu->id)->delete();
    Livewire::test(ViewImage::class, ['record' => $ubuntu->id])->assertSee('Not available here');
    expect(ProductAvailability::image($ubuntu)->suggest())->toBe(Region::query()->count());
    // Each region got its own zone's template.
    expect(ProductOffering::query()->where('product_id', $ubuntu->id)->pluck('offering_id')->unique())->toHaveCount(Region::query()->count());
});
