<?php

declare(strict_types=1);

use App\Models\Staff;
use App\Models\User;

/* The admin panel is for staff only: its own guard and accounts, MFA when required. */

it('lets active staff in and keeps portal users and inactive staff out', function (): void {
    $this->get('/admin')->assertRedirect('/admin/login');

    $this->actingAs(User::factory()->create())->get('/admin')->assertRedirect('/admin/login');

    $staff = Staff::query()->create(['name' => 'Ops', 'email' => 'ops@jeev.cloud', 'password' => 'a long staff password', 'is_active' => true]);
    $this->actingAs($staff, 'staff')->get('/admin')->assertOk()->assertSee('Jeev Cloud admin');

    $staff->forceFill(['is_active' => false])->save();
    $this->actingAs($staff->refresh(), 'staff')->get('/admin')->assertForbidden();
});

it('requires authenticator-app MFA whenever the platform setting says so', function (): void {
    $panel = filament()->getPanel('admin');

    config(['platform.admin.mfa_required' => true]);
    expect($panel->isMultiFactorAuthenticationRequired())->toBeTrue();
    config(['platform.admin.mfa_required' => false]);
    expect($panel->isMultiFactorAuthenticationRequired())->toBeFalse();
});

it('creates staff with a one-time password and deactivates them', function (): void {
    $this->artisan('platform:staff', ['email' => 'Priya@Jeev.cloud', '--name' => 'Priya'])->assertSuccessful();
    expect(Staff::query()->sole()->only(['email', 'name', 'is_active']))->toBe(['email' => 'priya@jeev.cloud', 'name' => 'Priya', 'is_active' => true]);

    $this->artisan('platform:staff', ['email' => 'priya@jeev.cloud', '--deactivate' => true])->assertSuccessful();
    expect(Staff::query()->sole()->is_active)->toBeFalse();
});
