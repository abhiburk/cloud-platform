<?php

declare(strict_types=1);

namespace Modules\Organizations\Application;

use App\Models\PersonalAccessToken;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Modules\Notifications\Application\Notifier;
use Modules\Notifications\Domain\Category;
use Modules\Notifications\Messages\PortalMessage;
use Modules\Organizations\Domain\Member;
use Modules\Organizations\Domain\Organization;
use Modules\Organizations\Domain\Role;

/**
 * Deleting one's own account (docs/CUSTOMER_PLAN.md §6). Refused while the person owns an organization that isn't
 * closed (transfer it or close it first). Otherwise: every membership, session, API token, passkey, notification and
 * the photo go; the user row stays, anonymised ("Deleted user", an address that can't receive mail, no password), so
 * activity that names them keeps its history without their details. The old address is told.
 */
final readonly class AccountDeletion
{
    public function __construct(private Notifier $notifier) {}

    /** @return list<string> names of the organizations the person owns and must hand over or close first */
    public function blockers(User $user): array
    {
        return array_values(Member::query()->where('user_id', $user->id)->where('role', Role::Owner)->get()
            ->map(fn (Member $m): ?Organization => Organization::query()->whereKey($m->organization_id)->whereNull('closed_at')->first())
            ->filter()->map(fn (Organization $o): string => $o->name)->all());
    }

    public function delete(User $user): void
    {
        $user = $user->fresh() ?? $user;   // every column, whatever loaded it
        $owned = $this->blockers($user);
        if ($owned !== []) {
            throw ValidationException::withMessages(['account' => 'You own '.implode(', ', $owned).'. Transfer ownership or close '.(count($owned) === 1 ? 'it' : 'them').' first.']);
        }
        $email = $user->email;
        DB::transaction(function () use ($user): void {
            Member::query()->where('user_id', $user->id)->delete();
            PersonalAccessToken::query()->where('tokenable_id', $user->id)->delete();
            DB::table('sessions')->where('user_id', $user->id)->delete();
            DB::table('notifications')->where('notifiable_id', $user->id)->delete();
            $user->passkeys()->delete();
            if ($user->avatar_path !== null) {
                Storage::disk('public')->delete($user->avatar_path);
            }
            $user->forceFill([
                'name' => 'Deleted user', 'email' => "deleted-{$user->id}@deleted.invalid", 'password' => Hash::make(Str::random(64)),
                'mobile' => null, 'country_code' => null, 'timezone' => null, 'avatar_path' => null, 'preferences' => null, 'sign_in_devices' => null,
                'current_organization_id' => null, 'remember_token' => null, 'two_factor_secret' => null, 'two_factor_recovery_codes' => null,
                'two_factor_confirmed_at' => null, 'deleted_at' => now(),
            ])->save();
        });
        $this->notifier->toAddress($email, new PortalMessage(Category::Security, 'Your account was deleted',
            "The account for {$email} and everything that was only yours (sign-ins, tokens, passkeys, notifications) were deleted. If this wasn't you, contact support at once.", template: 'account.deleted', vars: ['email' => $email]));
    }
}
