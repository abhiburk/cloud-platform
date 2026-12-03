<?php

declare(strict_types=1);

use App\Filament\Resources\Catalog\Pages\ManageRegions;
use App\Filament\Resources\Infrastructure\Pages\ListClouds;
use App\Filament\Resources\Infrastructure\Pages\ViewCloud;
use App\Models\Staff;
use Livewire\Livewire;
use Modules\Catalog\Domain\Region;
use Modules\Infrastructure\Application\Clouds;
use Modules\Infrastructure\Domain\Cloud;
use Modules\Infrastructure\Simulated\SimulatedCatalog;

/* Clouds and regions (ADMIN_PLAN §3): connections with encrypted keys, regions created in the portal on a cloud's place. */

beforeEach(function (): void {
    app(SimulatedCatalog::class)->seed();
    $this->actingAs(Staff::query()->create(['name' => 'Ops', 'email' => 'ops-clouds@jeev.cloud', 'password' => 'a long staff password', 'is_active' => true]), 'staff');
});

it('connects clouds, keeps keys encrypted and unshown, and checks them', function (): void {
    Livewire::test(ListClouds::class)->callAction('create', data: ['name' => 'Dev cloud', 'type' => 'simulated'])->assertHasNoActionErrors();
    expect(Cloud::query()->where('name', 'Dev cloud')->sole()->status)->toBe('connected');

    Livewire::test(ListClouds::class)->callAction('create', data: ['name' => 'Mumbai CloudStack', 'type' => 'cloudstack'])
        ->assertHasActionErrors(['endpoint', 'credentials_input.cloudstack.api_key', 'credentials_input.cloudstack.secret_key']);
    Livewire::test(ListClouds::class)->callAction('create', data: ['name' => 'Mumbai CloudStack', 'type' => 'cloudstack', 'endpoint' => 'https://cs.example.com/client/api',
        'credentials_input' => ['cloudstack' => ['api_key' => 'AK-123', 'secret_key' => 'SK-secret']]])->assertHasNoActionErrors();
    $cs = Cloud::query()->where('name', 'Mumbai CloudStack')->sole();
    expect($cs->status)->toBe('unsupported')->and($cs->credentials)->toBe(['api_key' => 'AK-123', 'secret_key' => 'SK-secret'])
        ->and(DB::table('clouds')->where('id', $cs->id)->value('credentials'))->not->toContain('SK-secret');

    // Editing with empty key fields keeps the saved keys; the page never shows them.
    Livewire::test(ViewCloud::class, ['record' => $cs->id])->assertDontSee('SK-secret')->assertSee('Connector coming')
        ->callAction('edit', data: ['name' => 'Mumbai CS', 'endpoint' => 'https://cs2.example.com/client/api', 'credentials_input' => ['cloudstack' => ['api_key' => 'AK-456', 'secret_key' => '']]])
        ->assertHasNoActionErrors();
    expect($cs->refresh()->credentials)->toBe(['api_key' => 'AK-456', 'secret_key' => 'SK-secret'])->and($cs->name)->toBe('Mumbai CS');
    expect(fn () => app(Clouds::class)->for($cs))->toThrow(RuntimeException::class);
});

it('creates a region on a cloud\'s free place, imports the rest hidden, and sends work to the region\'s cloud', function (): void {
    $cloud = Cloud::query()->create(['name' => 'Dev cloud', 'type' => 'simulated']);
    $places = app(Clouds::class)->places($cloud);
    [$first, $second] = array_keys($places);

    Livewire::test(ManageRegions::class)->callAction('create', data: ['cloud_id' => $cloud->id, 'provider_zone_id' => $first, 'code' => 'in-mum-9', 'name' => 'Mumbai 9', 'is_enabled' => true])
        ->assertHasNoActionErrors();
    $region = Region::query()->where('code', 'in-mum-9')->sole();
    expect($region->cloud_id)->toBe($cloud->id)->and($region->provider_zone_id)->toBe($first);
    // The same place cannot be used twice; the import adds only the other one, hidden.
    Livewire::test(ManageRegions::class)->callAction('create', data: ['cloud_id' => $cloud->id, 'provider_zone_id' => $first, 'code' => 'dup', 'name' => 'Dup'])
        ->assertHasActionErrors(['provider_zone_id']);
    Livewire::test(ManageRegions::class)->callAction('import', data: ['cloud_id' => $cloud->id])->assertHasNoActionErrors();
    expect(Region::query()->where('cloud_id', $cloud->id)->pluck('provider_zone_id')->sort()->values()->all())->toBe(collect([$first, $second])->sort()->values()->all())
        ->and(Region::query()->where('provider_zone_id', $second)->sole()->is_enabled)->toBeFalse();

    expect(app(Clouds::class)->forRegion($region->id)->zones())->not->toBeEmpty();
    Livewire::test(ViewCloud::class, ['record' => $cloud->id])->assertSee('Mumbai 9')->assertSee('Sizes: compute offerings');
});
