<?php

declare(strict_types=1);

use App\Filament\Resources\Organizations\Pages\ViewOrganization;
use App\Models\Staff;
use App\Models\User;
use Livewire\Livewire;
use Modules\Organizations\Application\OrganizationService;
use Modules\Organizations\Domain\StaffImpersonation;

/* Staff sign in as a customer for support: recorded, bannered, and the person's own security and money stay theirs. */

it('signs staff in as a member with a reason, shows it, refuses what only the person may do, and ends cleanly', function (): void {
    $staff = Staff::query()->create(['name' => 'Asha', 'email' => 'asha@jeev.cloud', 'password' => 'a long staff password', 'is_active' => true]);
    $owner = User::factory()->create(['name' => 'Ravi Menon'])->fresh();
    $org = app(OrganizationService::class)->create($owner, 'Globex');
    $other = app(OrganizationService::class)->create($owner, 'Initech');
    $owner->forceFill(['current_organization_id' => $other->id])->save();
    $this->actingAs($staff, 'staff');

    Livewire::test(ViewOrganization::class, ['record' => $org->id])
        ->callAction('signInAs', data: ['user_id' => $owner->id, 'reason' => ''])->assertHasActionErrors(['reason' => 'required']);
    Livewire::test(ViewOrganization::class, ['record' => $org->id])
        ->callAction('signInAs', data: ['user_id' => $owner->id, 'reason' => 'Ticket T-1042'])->assertHasNoActionErrors()->assertRedirect();

    $record = StaffImpersonation::query()->sole();
    expect($record->only(['staff_id', 'user_id', 'organization_id', 'reason']))->toBe(['staff_id' => $staff->id, 'user_id' => $owner->id, 'organization_id' => $org->id, 'reason' => 'Ticket T-1042'])
        ->and($record->ended_at)->toBeNull();
    $this->assertAuthenticatedAs($owner, 'web');
    // The browser keeps its session from the admin to the portal, whose pages call the API from its own origin.
    $this->withSession(session()->all())->withHeader('Origin', config('app.url'));

    $this->getJson('/api/v1/me')->assertOk()->assertJsonPath('data.impersonated_by.name', 'Asha')->assertJsonPath('data.current_organization.id', $org->id)
        ->assertJsonPath('data.pending_legal', []);
    $this->patchJson('/api/v1/me', ['name' => 'Someone else'])->assertForbidden()->assertJsonPath('code', 'staff_session');
    $this->putJson('/auth/user/password', ['current_password' => 'x', 'password' => 'y', 'password_confirmation' => 'y'])->assertForbidden();
    $this->postJson("/api/v1/organizations/{$org->id}/billing/top-up-link", ['amount' => '500'])->assertForbidden();
    $this->getJson("/api/v1/organizations/{$org->id}/members")->assertOk();   // looking around is fine
    expect($owner->refresh()->name)->toBe('Ravi Menon');

    $this->postJson('/api/v1/impersonation/end')->assertOk()->assertJsonPath('data.redirect', fn (string $url): bool => str_ends_with($url, "/admin/organizations/{$org->id}"));
    expect($record->refresh()->ended_at)->not->toBeNull()->and($owner->refresh()->current_organization_id)->toBe($other->id);
    $this->assertGuest('web');
    $this->assertAuthenticatedAs($staff, 'staff');
});
