<?php

declare(strict_types=1);

namespace Modules\Organizations\Application;

use App\Models\PersonalAccessToken;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Modules\Notifications\Application\Notifier;
use Modules\Notifications\Domain\Category;
use Modules\Notifications\Messages\PortalMessage;
use Modules\Organizations\Domain\Invitation;
use Modules\Organizations\Domain\Member;
use Modules\Organizations\Domain\Organization;
use Modules\Organizations\Domain\Permission;
use Modules\Organizations\Domain\Role;
use Modules\Organizations\Notifications\InvitedToOrganization;

/**
 * Organizations, members and invitations. Rules: exactly one owner, who can only hand over ownership by transfer and
 * cannot leave; nobody but the owner changes or removes the owner; members change their own role only by leaving;
 * an invitation is accepted once, by the verified account with the invited email, within 7 days.
 */
final class OrganizationService
{
    public function create(User $user, string $name): Organization
    {
        return DB::transaction(function () use ($user, $name): Organization {
            $organization = Organization::query()->create(['name' => $name, 'created_by' => $user->id]);
            $organization->forceFill(['account_number' => app(AccountNumbers::class)->next()])->save();
            $project = app(Projects::class)->defaultFor($organization, $user->id);
            $organization->members()->create(['user_id' => $user->id, 'role' => Role::Owner])->forceFill(['current_project_id' => $project->id])->save();
            $user->forceFill(['current_organization_id' => $organization->id])->save();

            return $organization;
        });
    }

    public function rename(Member $actor, Organization $organization, string $name): Organization
    {
        $this->authorize($actor, Permission::UpdateOrganization);
        $organization->update(['name' => $name]);

        return $organization;
    }

    public function switchTo(User $user, Member $member): void
    {
        $user->forceFill(['current_organization_id' => $member->organization_id])->save();
    }

    public function changeRole(Member $actor, Member $target, Role $role): Member
    {
        $this->authorize($actor, Permission::ManageMembers);
        if ($target->id === $actor->id) {
            throw ValidationException::withMessages(['role' => 'You cannot change your own role.']);
        }
        if ($target->role === Role::Owner || $role === Role::Owner) {
            throw ValidationException::withMessages(['role' => 'Ownership changes only by transfer, by the owner.']);
        }
        $target->update(['role' => $role]);
        app(Notifier::class)->toUser($target->user, new PortalMessage(Category::Team, "Your role in {$target->organization->name} changed",
            "You are now {$role->label()} in {$target->organization->name}, which changes what you can see and do there.", '/team', 'info', $target->organization_id, template: 'team.role_changed', vars: ['role' => $role->label()]));

        return $target;
    }

    /** Removes a member, or lets a member leave (the actor removing themself). */
    public function remove(Member $actor, Member $target): void
    {
        if ($target->id !== $actor->id) {
            $this->authorize($actor, Permission::ManageMembers);
        }
        if ($target->role === Role::Owner) {
            throw ValidationException::withMessages(['member' => $target->id === $actor->id
                ? 'Transfer ownership to someone else before leaving.'
                : 'The owner cannot be removed.']);
        }
        DB::transaction(function () use ($target): void {
            $user = $target->user;
            $target->delete();
            // Their API tokens for this organization stop working with the membership.
            PersonalAccessToken::query()->where('organization_id', $target->organization_id)->where('tokenable_id', $user->id)->delete();
            if ($user->current_organization_id === $target->organization_id) {
                $next = Member::query()->where('user_id', $user->id)->orderBy('created_at')->value('organization_id');
                $user->forceFill(['current_organization_id' => $next])->save();
            }
        });
    }

    public function transferOwnership(Member $actor, Member $target): void
    {
        $this->authorize($actor, Permission::TransferOwnership);
        if ($target->organization_id !== $actor->organization_id || $target->id === $actor->id) {
            throw ValidationException::withMessages(['member_id' => 'Choose another member of this organization.']);
        }
        DB::transaction(function () use ($actor, $target): void {
            // Demote first: the database allows only one owner at any moment.
            $actor->update(['role' => Role::Admin]);
            $target->update(['role' => Role::Owner]);
        });
    }

    /** @return array{0: Invitation, 1: string} the invitation and its token (only ever in the email) */
    public function invite(Member $actor, string $email, Role $role): array
    {
        $this->authorize($actor, Permission::ManageMembers);
        if (! in_array($role, Role::assignable(), true)) {
            throw ValidationException::withMessages(['role' => 'Invite as admin, billing or member.']);
        }
        $email = mb_strtolower(trim($email));
        $organization = $actor->organization;
        if ($organization->members()->whereHas('user', fn ($q) => $q->where('email', $email))->exists()) {
            throw ValidationException::withMessages(['email' => 'This person is already a member.']);
        }
        if ($this->open($organization)->where('email', $email)->exists()) {
            throw ValidationException::withMessages(['email' => 'This person already has a pending invitation. Resend it instead.']);
        }
        $token = Str::random(48);
        $invitation = DB::transaction(function () use ($organization, $email, $role, $actor, $token): Invitation {
            // An expired invitation for the same email is closed so the new one can take its place.
            $organization->invitations()->where('email', $email)->whereNull('accepted_at')->whereNull('revoked_at')->update(['revoked_at' => now()]);

            return $organization->invitations()->create([
                'email' => $email, 'role' => $role, 'token_hash' => Invitation::hash($token), 'invited_by' => $actor->user_id,
                'expires_at' => now()->addDays(Invitation::VALID_DAYS),
            ]);
        });
        Notification::route('mail', $email)->notify(new InvitedToOrganization($invitation, $token));

        return [$invitation, $token];
    }

    public function resend(Member $actor, Invitation $invitation): Invitation
    {
        $this->authorize($actor, Permission::ManageMembers);
        if (in_array($invitation->status(), ['accepted', 'revoked'], true)) {
            throw ValidationException::withMessages(['invitation' => 'This invitation is no longer open.']);
        }
        $token = Str::random(48);
        $invitation->forceFill(['token_hash' => Invitation::hash($token), 'expires_at' => now()->addDays(Invitation::VALID_DAYS)])->save();
        Notification::route('mail', $invitation->email)->notify(new InvitedToOrganization($invitation, $token));

        return $invitation;
    }

    public function revoke(Member $actor, Invitation $invitation): void
    {
        $this->authorize($actor, Permission::ManageMembers);
        if ($invitation->accepted_at === null && $invitation->revoked_at === null) {
            $invitation->forceFill(['revoked_at' => now()])->save();
        }
    }

    public function findByToken(string $token): ?Invitation
    {
        return Invitation::query()->where('token_hash', Invitation::hash($token))->first();
    }

    public function accept(User $user, string $token): Member
    {
        return DB::transaction(function () use ($user, $token): Member {
            $invitation = Invitation::query()->where('token_hash', Invitation::hash($token))->lockForUpdate()->first();
            $status = $invitation?->status();
            if ($invitation === null || $status !== 'pending') {
                throw ValidationException::withMessages(['invitation' => match ($status) {
                    'accepted' => 'This invitation has already been used.',
                    'expired' => 'This invitation has expired. Ask for a new one.',
                    default => 'This invitation is no longer valid.',
                }]);
            }
            if ($invitation->email !== $user->email) {
                throw ValidationException::withMessages(['invitation' => "This invitation is for {$invitation->email}. Sign in with that email to accept it."]);
            }
            if ($user->email_verified_at === null) {
                throw ValidationException::withMessages(['invitation' => 'Verify your email address first.']);
            }
            $organization = $invitation->organization;
            $member = $organization->memberFor($user) ?? $organization->members()->create(['user_id' => $user->id, 'role' => $invitation->role]);
            $invitation->forceFill(['accepted_at' => now(), 'accepted_by' => $user->id])->save();
            $user->forceFill(['current_organization_id' => $organization->id])->save();
            app(Notifier::class)->toMembers($organization, new PortalMessage(Category::Team, "{$user->name} joined {$organization->name}",
                "{$user->name} ({$user->email}) accepted the invitation and joined as {$member->role->label()}.", '/team', 'success', $organization->id, template: 'team.member_joined',
                vars: ['member' => $user->name, 'member_email' => $user->email, 'role' => $member->role->label()]),
                Permission::ManageMembers, except: $user->id);

            return $member;
        });
    }

    /** @return HasMany<Invitation, Organization> */
    private function open(Organization $organization): HasMany
    {
        return $organization->invitations()->whereNull('accepted_at')->whereNull('revoked_at')->where('expires_at', '>', now());
    }

    private function authorize(Member $actor, Permission $permission): void
    {
        if (! $actor->can($permission)) {
            throw new AuthorizationException('Your role in this organization cannot do that.');
        }
    }
}
