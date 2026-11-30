<?php

declare(strict_types=1);

use App\Filament\Pages\Branding;
use App\Filament\Resources\LegalDocuments\Pages\CreateLegalDocument;
use App\Filament\Resources\LegalDocuments\Pages\ListLegalDocuments;
use App\Models\Staff;
use App\Models\User;
use Modules\Site\Domain\Brand;
use Modules\Site\Domain\LegalDocument;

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

it('lets staff edit branding and manage legal documents, keeping published versions unchanged', function (): void {
    $staff = Staff::query()->create(['name' => 'Ops', 'email' => 'ops@jeev.cloud', 'password' => 'a long staff password', 'is_active' => true]);
    $this->actingAs($staff, 'staff');

    $this->get('/admin/branding')->assertOk()->assertSee('Sign-in panel');
    Livewire\Livewire::test(Branding::class)
        ->fillForm(['headline' => 'Servers in Frankfurt, billed by the hour.', 'highlights' => ['EU data residency']])
        ->call('save')->assertHasNoFormErrors();
    expect(Brand::current()->headline)->toBe('Servers in Frankfurt, billed by the hour.');

    $this->get('/admin/legal-documents')->assertOk();
    Livewire\Livewire::test(CreateLegalDocument::class)
        ->fillForm(['kind' => 'terms', 'title' => 'Terms of service', 'version' => '2026-12', 'effective_at' => now()->subMinute(), 'source' => 'written', 'content' => '<p>Our terms</p>'])
        ->call('create')->assertHasNoFormErrors();
    $document = LegalDocument::query()->sole();
    expect($document->external_url)->toBeNull()->and($document->isPublished())->toBeFalse();

    Livewire\Livewire::test(ListLegalDocuments::class)->callTableAction('publish', $document);
    expect($document->refresh()->isPublished())->toBeTrue();
    $this->get("/admin/legal-documents/{$document->id}/edit")->assertForbidden();
});
