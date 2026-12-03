<?php

declare(strict_types=1);

use App\Filament\Widgets\CloudHealthCard;
use App\Models\Staff;
use App\Models\StaffRole;
use App\Notifications\StaffAlert;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use Modules\Catalog\Domain\ProductOffering;
use Modules\Catalog\Domain\Size;
use Modules\Infrastructure\Domain\Connection;
use Modules\Infrastructure\Simulated\SimulatedCatalog;

/* Cloud health (docs/ADMIN_PLAN.md §7.7): connections checked, staff alerted about changes, once. */

it('alerts admins and operations when a connection goes down, comes back, or an offering in use leaves the cloud', function (): void {
    Notification::fake();
    app(SimulatedCatalog::class)->seed();
    importCatalog();
    $admin = Staff::query()->create(['name' => 'Asha', 'email' => 'asha-h@jeev.cloud', 'password' => 'a long staff password', 'is_active' => true]);
    $support = Staff::query()->create(['name' => 'Ravi', 'email' => 'ravi-h@jeev.cloud', 'password' => 'a long staff password', 'is_active' => true, 'role' => StaffRole::Support]);
    $connection = Connection::query()->sole();
    $root = $connection->parent_domain_id;

    $this->artisan('platform:cloud:health')->assertSuccessful();
    Notification::assertNothingSent();   // all well

    $connection->update(['parent_domain_id' => 'no-such-domain']);
    $this->artisan('platform:cloud:health')->assertSuccessful();
    Notification::assertSentTo($admin, StaffAlert::class, fn (StaffAlert $a): bool => str_contains($a->title, 'is not reachable'));
    Notification::assertNotSentTo($support, StaffAlert::class);
    expect($connection->refresh()->status)->toBe('error');

    $connection->update(['parent_domain_id' => $root]);
    $this->artisan('platform:cloud:health')->assertSuccessful();
    Notification::assertSentTo($admin, StaffAlert::class, fn (StaffAlert $a): bool => str_contains($a->title, 'connected again'));

    // An offered plan's compute offering disappears: one alert, not one every 5 minutes.
    $plan = Size::query()->where('code', 'starter')->sole();
    $plan->update(['cloudbill_offering' => 'compute.vm.starter', 'cloudbill_charge_type' => 'usage', 'cloudbill_meter' => 'compute.instance.hours', 'price_unit' => 'hour', 'is_enabled' => true]);
    ProductOffering::query()->where('product_id', $plan->id)->update(['offering_id' => 'gone']);
    $this->artisan('platform:cloud:health')->assertSuccessful();
    $this->artisan('platform:cloud:health')->assertSuccessful();
    Notification::assertSentToTimes($admin, StaffAlert::class, 3);
    Notification::assertSentTo($admin, StaffAlert::class, fn (StaffAlert $a): bool => str_contains($a->body, 'Compute plans Starter in'));

    $this->actingAs($admin, 'staff');
    Livewire::test(CloudHealthCard::class)->assertSee('Cloud health')->assertSee($connection->name)->assertSee('Connected');
});
