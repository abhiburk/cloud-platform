<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Support\Facades\Notification;
use Modules\Organizations\Domain\Invitation;
use Modules\Organizations\Domain\Member;
use Modules\Organizations\Domain\Organization;
use Modules\Organizations\Notifications\InvitedToOrganization;

/* Organizations, roles, invitations and switching (slice 2a). */

beforeEach(function (): void {
    Notification::fake();
    $this->owner = makeUser(['name' => 'Owen Owner', 'email' => 'owner@globex.in']);
    $this->org = $this->actingAs($this->owner)->postJson('/api/v1/organizations', ['name' => 'Globex Technologies'])->assertCreated()->json('data.id');
});

/** A verified user as the database has it (all columns loaded, as in a real request). */
function makeUser(array $attributes = []): User
{
    return User::factory()->create($attributes)->fresh() ?? throw new LogicException;
}

/** Adds $user to the test organization with $role and returns the member id. */
function addMember(string $orgId, User $user, string $role): string
{
    return Member::query()->create(['organization_id' => $orgId, 'user_id' => $user->id, 'role' => $role])->id;
}

/** Invites $email as $role from the current actor and returns the emailed token. */
function inviteToken($test, string $orgId, string $email, string $role = 'member'): string
{
    $test->postJson("/api/v1/organizations/{$orgId}/invitations", ['email' => $email, 'role' => $role])->assertCreated();
    $token = null;
    Notification::assertSentOnDemand(InvitedToOrganization::class, function (InvitedToOrganization $n, array $channels, object $notifiable) use ($email, &$token): bool {
        if (($notifiable->routes['mail'] ?? null) !== mb_strtolower($email)) {
            return false;
        }
        preg_match('~/invitations/([A-Za-z0-9]+)$~', $n->toMail($notifiable)->actionUrl, $m);
        $token = $m[1] ?? null;

        return true;
    });

    return (string) $token;
}

it('creates an organization owned by its creator and shows it as current in /me', function (): void {
    $this->getJson('/api/v1/me')->assertOk()
        ->assertJsonPath('data.current_organization.name', 'Globex Technologies')
        ->assertJsonPath('data.current_organization.role', 'owner')
        ->assertJsonPath('data.organization_count', 1);
    expect($this->getJson('/api/v1/me')->json('data.current_organization.permissions'))->toContain('organization.transfer', 'billing.details');

    $this->getJson('/api/v1/organizations')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.role', 'owner');
});

it('hides organizations from people who are not members (404, never 403)', function (): void {
    $this->actingAs(makeUser());

    foreach (['get' => '', 'patch' => '', 'post' => '/switch'] as $method => $path) {
        $this->json($method, "/api/v1/organizations/{$this->org}{$path}", ['name' => 'Hijacked'])->assertNotFound();
    }
    $this->getJson("/api/v1/organizations/{$this->org}/members")->assertNotFound();
    $this->postJson("/api/v1/organizations/{$this->org}/invitations", ['email' => 'x@y.in', 'role' => 'admin'])->assertNotFound();
    expect(Organization::query()->find($this->org)->name)->toBe('Globex Technologies');
});

it('requires a verified email for organization endpoints', function (): void {
    $this->actingAs(User::factory()->unverified()->create()->fresh());

    $this->postJson('/api/v1/organizations', ['name' => 'Initech'])->assertForbidden();
});

it('applies each role\'s permissions', function (): void {
    $roles = [];
    foreach (['admin', 'billing', 'member'] as $role) {
        $roles[$role] = makeUser();
        addMember($this->org, $roles[$role], $role);
    }

    // Renaming: owner and admin.
    $this->actingAs($roles['admin'])->patchJson("/api/v1/organizations/{$this->org}", ['name' => 'Globex Tech'])->assertOk();
    $this->actingAs($roles['billing'])->patchJson("/api/v1/organizations/{$this->org}", ['name' => 'Nope'])->assertForbidden();
    $this->actingAs($roles['member'])->patchJson("/api/v1/organizations/{$this->org}", ['name' => 'Nope'])->assertForbidden();

    // Everyone sees the members; only owner and admin invite.
    $this->actingAs($roles['member'])->getJson("/api/v1/organizations/{$this->org}/members")->assertOk()->assertJsonCount(4, 'data')->assertJsonPath('data.0.role', 'owner');
    $this->actingAs($roles['billing'])->postJson("/api/v1/organizations/{$this->org}/invitations", ['email' => 'a@b.in', 'role' => 'member'])->assertForbidden();
    $this->actingAs($roles['admin'])->postJson("/api/v1/organizations/{$this->org}/invitations", ['email' => 'a@b.in', 'role' => 'billing'])->assertCreated();
    $this->actingAs($roles['member'])->getJson("/api/v1/organizations/{$this->org}/invitations")->assertForbidden();

    // Billing details belong to owner and billing only.
    $this->actingAs($roles['billing'])->getJson('/api/v1/me')->assertOk();
    expect($this->actingAs($roles['billing'])->getJson("/api/v1/organizations/{$this->org}")->json('data.permissions'))->toContain('billing.details')
        ->and($this->actingAs($roles['admin'])->getJson("/api/v1/organizations/{$this->org}")->json('data.permissions'))->not->toContain('billing.details');
});

it('keeps exactly one owner: no promoting to owner, no touching the owner, transfer is the only way', function (): void {
    $admin = makeUser();
    $adminMember = addMember($this->org, $admin, 'admin');
    $ownerMember = Member::query()->where('user_id', $this->owner->id)->value('id');

    $this->actingAs($admin)->patchJson("/api/v1/organizations/{$this->org}/members/{$adminMember}", ['role' => 'member'])->assertUnprocessable();   // own role
    $this->actingAs($admin)->patchJson("/api/v1/organizations/{$this->org}/members/{$ownerMember}", ['role' => 'member'])->assertUnprocessable();
    $this->actingAs($admin)->deleteJson("/api/v1/organizations/{$this->org}/members/{$ownerMember}")->assertUnprocessable();
    $this->actingAs($this->owner)->patchJson("/api/v1/organizations/{$this->org}/members/{$adminMember}", ['role' => 'owner'])->assertUnprocessable();
    $this->actingAs($admin)->postJson("/api/v1/organizations/{$this->org}/transfer-ownership", ['member_id' => $ownerMember])->assertForbidden();

    // The owner cannot leave without handing over.
    $this->actingAs($this->owner)->deleteJson("/api/v1/organizations/{$this->org}/members/{$ownerMember}")->assertUnprocessable()->assertJsonValidationErrors('member');

    $this->actingAs($this->owner)->postJson("/api/v1/organizations/{$this->org}/transfer-ownership", ['member_id' => $adminMember])->assertNoContent();
    expect(Member::query()->find($adminMember)->role->value)->toBe('owner')
        ->and(Member::query()->find($ownerMember)->role->value)->toBe('admin')
        ->and(Member::query()->where('organization_id', $this->org)->where('role', 'owner')->count())->toBe(1);

    // Now the former owner can leave, and their current organization is cleared.
    $this->actingAs($this->owner)->deleteJson("/api/v1/organizations/{$this->org}/members/{$ownerMember}")->assertNoContent();
    expect($this->owner->refresh()->current_organization_id)->toBeNull();
});

it('lets the invited person join with the invited role, once', function (): void {
    $token = inviteToken($this, $this->org, 'Priya@Globex.in', 'billing');
    $this->getJson("/api/v1/invitations/{$token}")->assertOk()
        ->assertJsonPath('data.organization', 'Globex Technologies')->assertJsonPath('data.role', 'billing')
        ->assertJsonPath('data.email', 'priya@globex.in')->assertJsonPath('data.status', 'pending')->assertJsonPath('data.invited_by', 'Owen Owner');

    // Someone else, even signed in and verified, cannot use it.
    $this->actingAs(makeUser(['email' => 'mallory@globex.in']))->postJson("/api/v1/invitations/{$token}/accept")
        ->assertUnprocessable()->assertJsonPath('errors.invitation.0', 'This invitation is for priya@globex.in. Sign in with that email to accept it.');

    $priya = makeUser(['email' => 'priya@globex.in']);
    $this->actingAs($priya)->postJson("/api/v1/invitations/{$token}/accept")->assertOk()->assertJsonPath('data.role', 'billing');
    expect($priya->refresh()->current_organization_id)->toBe($this->org);

    $this->actingAs($priya)->postJson("/api/v1/invitations/{$token}/accept")->assertUnprocessable()->assertJsonPath('errors.invitation.0', 'This invitation has already been used.');
    $this->getJson("/api/v1/invitations/{$token}")->assertJsonPath('data.status', 'accepted');
});

it('refuses expired invitations, revoked ones and inviting existing members; resend issues a new link', function (): void {
    $first = inviteToken($this, $this->org, 'rahul@globex.in');
    $this->postJson("/api/v1/organizations/{$this->org}/invitations", ['email' => 'rahul@globex.in', 'role' => 'member'])->assertUnprocessable()->assertJsonValidationErrors('email');
    $this->postJson("/api/v1/organizations/{$this->org}/invitations", ['email' => 'owner@globex.in', 'role' => 'admin'])->assertUnprocessable()->assertJsonValidationErrors('email');
    $this->postJson("/api/v1/organizations/{$this->org}/invitations", ['email' => 'boss@globex.in', 'role' => 'owner'])->assertUnprocessable()->assertJsonValidationErrors('role');

    $invitation = Invitation::query()->where('email', 'rahul@globex.in')->sole();
    Notification::fake();
    $this->postJson("/api/v1/organizations/{$this->org}/invitations/{$invitation->id}/resend")->assertOk();
    $rahul = makeUser(['email' => 'rahul@globex.in']);
    $this->actingAs($rahul)->postJson("/api/v1/invitations/{$first}/accept")->assertUnprocessable();   // the old link stopped working

    $this->travel(Invitation::VALID_DAYS + 1)->days();
    $this->actingAs($this->owner)->getJson("/api/v1/organizations/{$this->org}/invitations")->assertJsonPath('data.0.status', 'expired');

    $this->actingAs($this->owner)->deleteJson("/api/v1/organizations/{$this->org}/invitations/{$invitation->id}")->assertNoContent();
    $this->getJson("/api/v1/organizations/{$this->org}/invitations")->assertJsonCount(0, 'data');
});

it('switches only between the user\'s own organizations', function (): void {
    $second = $this->postJson('/api/v1/organizations', ['name' => 'Globex Labs'])->assertCreated()->json('data.id');
    $this->getJson('/api/v1/me')->assertJsonPath('data.current_organization.id', $second)->assertJsonPath('data.organization_count', 2);

    $this->postJson("/api/v1/organizations/{$this->org}/switch")->assertOk();
    $this->getJson('/api/v1/me')->assertJsonPath('data.current_organization.id', $this->org);

    $foreign = $this->actingAs(makeUser())->postJson('/api/v1/organizations', ['name' => 'Initech'])->json('data.id');
    $this->actingAs($this->owner)->postJson("/api/v1/organizations/{$foreign}/switch")->assertNotFound();
});
