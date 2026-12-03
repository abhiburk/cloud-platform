<?php

declare(strict_types=1);

use App\Filament\Resources\Catalog\Pages\ManageCloudServices;
use App\Models\Staff;
use Livewire\Livewire;
use Modules\Catalog\Domain\CloudService;
use Modules\Catalog\Domain\CloudServiceCharge;
use Modules\Catalog\Domain\Extra;
use Modules\Infrastructure\Services\Definitions;

/* Cloud services (docs/ADMIN_PLAN.md §3a): every feature is offered or not; each billable unit is free or billed. */

beforeEach(function (): void {
    $this->actingAs(Staff::query()->create(['name' => 'Ops', 'email' => 'ops-svc@jeev.cloud', 'password' => 'a long staff password', 'is_active' => true]), 'staff');
});

it('lists every service of the catalogue with its billing, and only plan or unit services have units', function (): void {
    expect(CloudService::query()->count())->toBe(count(Definitions::all()));
    foreach (CloudService::query()->with('charges')->get() as $service) {
        $units = array_keys($service->definition()->units);
        expect($service->charges->pluck('unit')->sort()->values()->all())->toBe(collect($units)->sort()->values()->all());
        expect($service->definition()->billing === 'units' || $units === [])->toBeTrue();
    }
    Livewire::test(ManageCloudServices::class)->assertSee('Firewall rules')->assertSee('Free (nothing to bill)')->assertSee('Through plans')->assertSee('Networking');
});

it('bills a unit at a price kept in Options and licences, or makes it free', function (): void {
    $price = Extra::query()->create(['code' => 'lb-hour', 'kind' => Extra::CLOUD_UNIT, 'name' => 'Load balancer hour', 'cloudbill_offering' => 'network.lb.hourly',
        'cloudbill_charge_type' => 'usage', 'cloudbill_meter' => 'network.lb.hours', 'price_unit' => 'hour', 'is_enabled' => true]);
    $lb = CloudService::query()->findOrFail('load_balancers');

    Livewire::test(ManageCloudServices::class)->mountTableAction('edit', $lb)
        ->setTableActionData(['is_enabled' => true, 'charges' => ['record-'.$lb->charges()->value('id') => ['billing' => 'billed', 'extra_id' => null]]])
        ->callMountedTableAction()->assertHasTableActionErrors();
    Livewire::test(ManageCloudServices::class)->mountTableAction('edit', $lb)
        ->setTableActionData(['is_enabled' => true, 'name' => 'Load balancing', 'charges' => ['record-'.$lb->charges()->value('id') => ['billing' => 'billed', 'extra_id' => $price->id]]])
        ->callMountedTableAction()->assertHasNoTableActionErrors();
    expect($lb->refresh()->is_enabled)->toBeTrue()->and($lb->label())->toBe('Load balancing')
        ->and(CloudServiceCharge::query()->where('service_key', 'load_balancers')->value('extra_id'))->toBe($price->id);

    Livewire::test(ManageCloudServices::class)->mountTableAction('edit', $lb)
        ->setTableActionData(['charges' => ['record-'.$lb->charges()->value('id') => ['billing' => 'free', 'extra_id' => $price->id]]])
        ->callMountedTableAction()->assertHasNoTableActionErrors();
    expect(CloudServiceCharge::query()->where('service_key', 'load_balancers')->value('extra_id'))->toBeNull();
});

it('offers a service only with what it builds on', function (): void {
    CloudService::query()->whereKey('static_nat')->update(['is_enabled' => true]);
    CloudService::query()->whereKey('public_ips')->update(['is_enabled' => false]);
    expect(CloudService::offered('static_nat'))->toBeFalse();
    CloudService::query()->whereKey('public_ips')->update(['is_enabled' => true]);
    expect(CloudService::offered('static_nat'))->toBeTrue()->and(CloudService::offered('firewall_rules'))->toBeFalse();
});
