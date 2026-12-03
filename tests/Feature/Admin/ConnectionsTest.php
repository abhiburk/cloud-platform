<?php

declare(strict_types=1);

use App\Filament\Resources\Catalog\Pages\ManageRegions;
use App\Filament\Resources\Catalog\Pages\ViewRegion;
use App\Filament\Resources\Infrastructure\Pages\ListConnections;
use App\Filament\Resources\Infrastructure\Pages\ManageProviders;
use App\Filament\Resources\Infrastructure\Pages\ViewConnection;
use App\Filament\Widgets\InventoryTable;
use App\Filament\Widgets\RelatedRecordsTable;
use App\Models\Staff;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Modules\Catalog\Domain\CloudService;
use Modules\Catalog\Domain\Region;
use Modules\Infrastructure\Application\Connections;
use Modules\Infrastructure\Contracts\InventoryKind;
use Modules\Infrastructure\Domain\Connection;
use Modules\Infrastructure\Domain\Provider;
use Modules\Infrastructure\Simulated\SimulatedCatalog;

/* Providers, connections and regions (docs/ADMIN_PLAN.md §3). */

beforeEach(function (): void {
    app(SimulatedCatalog::class)->seed();
    $this->actingAs(Staff::query()->create(['name' => 'Ops', 'email' => 'ops-conn@jeev.cloud', 'password' => 'a long staff password', 'is_active' => true]), 'staff');
    $this->cloudstack = Provider::query()->where('code', 'cloudstack')->sole();
});

it('seeds the providers; only those with a connector can be enabled', function (): void {
    expect(Provider::query()->orderBy('sort')->pluck('code')->all())->toBe(['cloudstack', 'proxmox', 'openstack', 'ceph'])
        ->and(Provider::query()->where('is_enabled', true)->pluck('code')->all())->toBe(['cloudstack']);
    Livewire::test(ManageProviders::class)->assertSee('Connector coming')
        ->mountTableAction('edit', Provider::query()->where('code', 'ceph')->sole())->assertTableActionDataSet(['name' => 'Ceph']);
});

it('creates a CloudStack connection only with its parent domain, verifies the domain, and keeps keys encrypted', function (): void {
    Http::fake(['cs.example.com/*' => Http::response(['listzonesresponse' => ['errorcode' => 401, 'errortext' => 'unable to verify user credentials']], 401)]);
    Livewire::test(ListConnections::class)->callAction('create', data: ['provider_id' => $this->cloudstack->id, 'name' => 'Mumbai CloudStack', 'code' => 'cs-mum',
        'endpoint' => 'https://cs.example.com/client/api', 'services' => ['virtual_machines']])
        ->assertHasActionErrors(['parent_domain_id', 'credentials_input.cloudstack.api_key', 'credentials_input.cloudstack.secret_key']);
    Livewire::test(ListConnections::class)->callAction('create', data: ['provider_id' => $this->cloudstack->id, 'name' => 'Mumbai CloudStack', 'code' => 'cs-mum',
        'endpoint' => 'https://cs.example.com/client/api', 'parent_domain_id' => 'dom-1', 'services' => ['virtual_machines', 'volumes'],
        'credentials_input' => ['cloudstack' => ['api_key' => 'AK-1', 'secret_key' => 'SK-secret']], 'is_active' => true])->assertHasNoActionErrors();
    $real = Connection::query()->where('code', 'cs-mum')->sole();
    expect($real->credentials)->toBe(['api_key' => 'AK-1', 'secret_key' => 'SK-secret'])->and($real->status)->toBe('error')->and($real->last_error)->toBe('CloudStack refused these API keys.')
        ->and(DB::table('connections')->where('id', $real->id)->value('credentials'))->not->toContain('SK-secret');
    Livewire::test(ViewConnection::class, ['record' => $real->id])->assertDontSee('SK-secret')
        ->callAction('edit', data: ['name' => 'Mumbai CS', 'code' => 'cs-mum', 'endpoint' => 'https://cs.example.com/client/api', 'parent_domain_id' => 'dom-1', 'services' => ['virtual_machines'],
            'credentials_input' => ['cloudstack' => ['api_key' => 'AK-2', 'secret_key' => '']]])->assertHasNoActionErrors();
    expect($real->refresh()->credentials)->toBe(['api_key' => 'AK-2', 'secret_key' => 'SK-secret']);

    // The simulator: a wrong parent domain fails the check; the right one connects.
    Livewire::test(ListConnections::class)->callAction('create', data: ['provider_id' => $this->cloudstack->id, 'name' => 'Sim', 'code' => 'sim', 'simulated' => true,
        'parent_domain_id' => 'no-such-domain', 'services' => ['virtual_machines', 'isolated_networks'], 'is_active' => true])->assertHasNoActionErrors();
    $sim = Connection::query()->where('code', 'sim')->sole();
    expect($sim->status)->toBe('error')->and($sim->last_error)->toContain('parent domain');
    $sim->update(['parent_domain_id' => 'sim-domain-jeev']);
    expect(app(Connections::class)->check($sim->refresh()->load('provider')))->toBeTrue();
});

it('lists the inventory from the cloud within the parent domain, and saves settings chosen from it', function (): void {
    $sim = Connection::query()->create(['provider_id' => $this->cloudstack->id, 'name' => 'Sim', 'code' => 'sim', 'simulated' => true, 'parent_domain_id' => 'sim-domain-jeev',
        'services' => ['virtual_machines', 'isolated_networks']]);
    app(Connections::class)->check($sim->load('provider'));
    foreach (InventoryKind::cases() as $kind) {
        expect(app(Connections::class)->inventory($sim, $kind))->not->toBeEmpty();
    }
    expect(collect(app(Connections::class)->inventory($sim, InventoryKind::Domains))->pluck('name')->all())->toBe(['jeev']);   // only the parent domain and below
    Livewire::test(InventoryTable::class, ['connectionId' => $sim->id, 'kind' => 'compute_offerings'])->assertSee('Starter');

    Livewire::test(ViewConnection::class, ['record' => $sim->id])->assertSee('Zones')->assertSee('Offerings')->assertSee('jeev (ROOT/jeev)')
        ->callAction('settings', data: ['settings' => ['expunge_on_delete' => false, 'template_filter' => 'featured'], 'extra_settings' => ['vm_ha' => 'true']])
        ->assertHasNoActionErrors();
    $sim->refresh();
    expect($sim->setting('template_filter'))->toBe('featured')->and($sim->setting('expunge_on_delete'))->toBeFalse()
        ->and($sim->setting('api_timeout'))->toBe(30)->and($sim->extra_settings)->toBe(['vm_ha' => 'true']);
});

it('creates a region on a free zone of a connection, imports the rest hidden, and routes work to it', function (): void {
    $sim = Connection::query()->create(['provider_id' => $this->cloudstack->id, 'name' => 'Sim', 'code' => 'sim', 'simulated' => true, 'parent_domain_id' => 'sim-domain-root',
        'services' => ['virtual_machines']]);
    app(Connections::class)->check($sim->load('provider'));
    [$first, $second] = array_keys(app(Connections::class)->places($sim));

    Livewire::test(ManageRegions::class)->callAction('create', data: ['connection_id' => $sim->id, 'provider_zone_id' => $first, 'code' => 'in-mum-9', 'name' => 'Mumbai 9'])->assertHasNoActionErrors();
    Livewire::test(ManageRegions::class)->callAction('create', data: ['connection_id' => $sim->id, 'provider_zone_id' => $first, 'code' => 'dup', 'name' => 'Dup'])->assertHasActionErrors(['provider_zone_id']);
    Livewire::test(ManageRegions::class)->callAction('import', data: ['connection_id' => $sim->id])->assertHasNoActionErrors();
    expect(Region::query()->where('provider_zone_id', $second)->sole()->is_enabled)->toBeFalse();
    expect(app(Connections::class)->forRegion(Region::query()->where('code', 'in-mum-9')->sole()->id)->zones())->not->toBeEmpty();
});

it('turns a zone into a region from the connection page, and keeps each service\'s choices per region', function (): void {
    $sim = Connection::query()->create(['provider_id' => $this->cloudstack->id, 'name' => 'Sim', 'code' => 'sim', 'simulated' => true, 'parent_domain_id' => 'sim-domain-root',
        'services' => ['virtual_machines', 'volumes', 'isolated_networks', 'object_storage']]);
    app(Connections::class)->check($sim->load('provider'));
    $zone = array_key_first(app(Connections::class)->places($sim));

    Livewire::test(InventoryTable::class, ['connectionId' => $sim->id, 'kind' => 'zones'])
        ->callTableAction('useAsRegion', $zone, data: ['code' => 'in-mum-7', 'name' => 'Mumbai 7', 'country_code' => 'in'])->assertHasNoTableActionErrors();
    $region = Region::query()->where('code', 'in-mum-7')->sole();
    expect($region->provider_zone_id)->toBe($zone)->and($region->country_code)->toBe('IN')->and($region->is_enabled)->toBeFalse();
    Livewire::test(InventoryTable::class, ['connectionId' => $sim->id, 'kind' => 'zones'])->assertSee('Mumbai 7 (hidden)');

    $options = app(Connections::class)->options($sim, InventoryKind::NetworkOfferings);
    $network = array_key_first($options);
    Livewire::test(RelatedRecordsTable::class, ['scope' => 'region.services', 'ownerId' => $region->id])
        ->assertSee('Volumes')->assertDontSee('Load balancers')   // only what the connection provides
        ->callTableAction('configure', CloudService::query()->findOrFail('isolated_networks'), data: ['settings' => ['network_offerings' => [], 'default_network_offering' => $network]])->assertHasNoTableActionErrors()
        ->assertSee('Default for a customer\'s first network: '.$options[$network]);
    expect(app(Connections::class)->regionSetting($region->id, 'isolated_networks', 'default_network_offering'))->toBe($network);
    Livewire::test(ViewRegion::class, ['record' => $region->id])->assertSee('Services in this region')->assertSee('Mumbai 7');
});
